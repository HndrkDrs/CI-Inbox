<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\Email;
use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Models\Thread;
use CiInbox\App\Repositories\EmailRepositoryInterface;
use CiInbox\App\Repositories\ThreadRepositoryInterface;
use CiInbox\Modules\Smtp\SmtpClientInterface;
use CiInbox\Modules\Smtp\SmtpConfig;
use CiInbox\Modules\Smtp\EmailMessage;
use Psr\Log\LoggerInterface;
use Carbon\Carbon;

/**
 * Email Send Service
 * 
 * Business logic for sending emails via SMTP
 */
class EmailSendService
{
    public function __construct(
        private SmtpClientInterface $smtpClient,
        private EmailRepositoryInterface $emailRepository,
        private ThreadRepositoryInterface $threadRepository,
        private LoggerInterface $logger,
        private SmtpConfig $smtpConfig,
        private ?WebhookService $webhookService = null,
        private ?MailboxSmtp $mailboxSmtp = null,
        private ?SentFolderService $sentFolder = null
    ) {}

    /**
     * Keep the sent files with the e-mail (downloadable in the thread).
     */
    private function storeAttachments(Email $email, ?OutgoingAttachments $files): void
    {
        if ($files === null || $files->isEmpty() || !$email->id) {
            return;
        }
        $email->attachment_metadata = $files->storeFor((int) $email->id);
        $email->has_attachments = true;
        $this->emailRepository->save($email);
        if ($email->thread_id) {
            Thread::where('id', $email->thread_id)->update(['has_attachments' => true]);
        }
    }

    /**
     * After sending: copy into the mailbox's sent folder (never fails the send).
     */
    private function storeInSentFolder(?int $accountId): void
    {
        $this->sentFolder?->store($accountId, $this->smtpClient->getLastSentMessage());
    }

    /**
     * SMTP settings for the mailbox the mail goes out from.
     */
    private function smtpFor(?int $accountId): SmtpConfig
    {
        return $this->mailboxSmtp?->configFor($accountId) ?? $this->smtpConfig;
    }

    /**
     * Send new email
     * 
     * @param array $data Email data
     * @return Email Sent email record
     */
    public function sendEmail(array $data, ?OutgoingAttachments $files = null): Email
    {
        $this->logger->info('Sending new email', [
            'subject' => $data['subject'],
            'to' => $data['to']
        ]);

        // Connect to SMTP (settings of the sending mailbox)
        $smtp = $this->smtpFor(isset($data['imap_account_id']) ? (int) $data['imap_account_id'] : null);
        $this->smtpClient->connect($smtp);
        
        // Get signature if provided
        $signature = $this->getSignature($data);
        
        // Prepare body with signature
        $bodyText = $data['body_text'] ?? strip_tags($data['body_html'] ?? '');
        $bodyHtml = $data['body_html'] ?? nl2br(htmlspecialchars($data['body_text'] ?? '', ENT_QUOTES, 'UTF-8'));
        
        if ($signature) {
            $bodyText .= "\n\n" . strip_tags($signature);
            $bodyHtml .= "<br /><br />" . nl2br($signature);
        }

        // Create message
        // Same Message-ID in the mail and in the DB, so answers to it can
        // be matched to the thread on import (In-Reply-To/References).
        $messageId = $this->generateMessageId($smtp);

        $message = new EmailMessage(
            subject: $data['subject'],
            bodyText: $bodyText,
            bodyHtml: $bodyHtml,
            to: $this->parseRecipients($data['to']),
            cc: $this->parseRecipients($data['cc'] ?? []),
            bcc: $this->parseRecipients($data['bcc'] ?? []),
            attachments: $files?->forMessage() ?? [],
            messageId: $messageId
        );

        // Send via SMTP
        $this->smtpClient->send($message);
        $this->smtpClient->disconnect();
        $this->storeInSentFolder(isset($data['imap_account_id']) ? (int) $data['imap_account_id'] : null);
        
        // Create thread if not provided
        $threadId = $data['thread_id'] ?? null;
        if ($threadId === null) {
            $thread = $this->createNewThreadForEmail($data);
            $threadId = $thread->id;
            $this->logger->info('Created new thread for outgoing email', [
                'thread_id' => $threadId,
                'subject' => $data['subject']
            ]);
        }

        // Save to database
        $email = new Email();
        $email->thread_id = $threadId;
        $email->imap_account_id = $data['imap_account_id'];
        $email->message_id = $messageId;
        $email->subject = $data['subject'];
        $email->from_email = $smtp->fromEmail;
        $email->from_name = $smtp->fromName;
        $email->to_addresses = $this->parseRecipients($data['to']);
        $email->cc_addresses = !empty($data['cc']) ? $this->parseRecipients($data['cc']) : null;
        $email->body_plain = $data['body_text'] ?? strip_tags($data['body_html'] ?? '');
        $email->body_html = $data['body_html'] ?? nl2br(htmlspecialchars($data['body_text'] ?? '', ENT_QUOTES, 'UTF-8'));
        $email->direction = 'outgoing';
        $email->sent_at = Carbon::now();
        
        $this->emailRepository->save($email);
        $this->storeAttachments($email, $files);

        $this->logger->info('Email sent and saved', [
            'email_id' => $email->id,
            'message_id' => $messageId
        ]);

        // Dispatch webhook event
        if ($this->webhookService) {
            $this->webhookService->dispatch('email.sent', [
                'email_id' => $email->id,
                'thread_id' => $email->thread_id,
                'subject' => $email->subject,
                'to' => $email->to_addresses,
                'from' => $smtp->fromEmail,
                'sent_at' => $email->sent_at->toIso8601String()
            ]);
        }

        return $email;
    }

    /**
     * Resolve which shared mailbox (IMAP account) a reply/forward belongs to.
     *
     * Order: explicitly requested account > account the thread's mail arrived
     * in (latest incoming) > default account > first active account.
     * Replaces the old hardcoded fallback to account ID 4.
     *
     * @throws \RuntimeException if no IMAP account exists at all
     */
    public function resolveImapAccountId(int $threadId, ?int $requestedAccountId = null, ?int $userId = null): int
    {
        // The team mailbox the conversation belongs to, else the account
        // the latest incoming mail arrived in
        $fromThread = Thread::where('id', $threadId)->value('imap_account_id')
            ?: Email::where('thread_id', $threadId)
                ->where('direction', 'incoming')
                ->whereNotNull('imap_account_id')
                ->orderByDesc('id')
                ->value('imap_account_id');

        if ($requestedAccountId !== null && $requestedAccountId > 0) {
            if ($this->mayUseAccount($requestedAccountId, $userId, $fromThread ? (int) $fromThread : null)) {
                return $requestedAccountId;
            }
            $this->logger->warning('Requested IMAP account not allowed for user, using thread account', [
                'thread_id' => $threadId,
                'requested' => $requestedAccountId,
                'user_id' => $userId
            ]);
        }

        if ($fromThread) {
            return (int) $fromThread;
        }

        return $this->defaultAccountId($threadId);
    }

    /**
     * Account for a new (non-reply) e-mail: the user's own account if
     * requested and owned, otherwise the shared default account.
     */
    public function resolveSendAccountId(?int $requestedAccountId, ?int $userId): int
    {
        if ($requestedAccountId !== null && $requestedAccountId > 0
            && $this->mayUseAccount($requestedAccountId, $userId, null)) {
            return $requestedAccountId;
        }
        return $this->defaultAccountId(null);
    }

    /**
     * A user may send from: an account they own, the shared default
     * account, or the account the thread was received on. Without a user
     * context (CLI, tests) only existence is checked.
     */
    public function mayUseAccount(int $accountId, ?int $userId, ?int $threadAccountId): bool
    {
        $account = ImapAccount::find($accountId);
        if (!$account) {
            return false;
        }
        if ($userId === null) {
            return true;
        }
        // Team mailboxes: visibility is checked by MailboxAccessMiddleware
        return (int) $account->user_id === $userId
            || (bool) ($account->is_default ?? false)
            || (bool) ($account->is_shared ?? false)
            || ($threadAccountId !== null && $threadAccountId === $accountId);
    }

    private function defaultAccountId(?int $threadId): int
    {
        $fallback = ImapAccount::where('is_active', true)
            ->orderByDesc('is_shared')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id');
        if ($fallback) {
            $this->logger->info('Using default IMAP account', [
                'thread_id' => $threadId,
                'imap_account_id' => $fallback
            ]);
            return (int) $fallback;
        }

        throw new \RuntimeException('No IMAP account configured');
    }

    /**
     * Reply to thread
     * 
     * @param int $threadId Thread ID
     * @param string $body Reply body
     * @param int $imapAccountId IMAP account ID
     * @return Email Sent reply
     */
    public function replyToThread(int $threadId, string $body, int $imapAccountId, ?OutgoingAttachments $files = null): Email
    {
        $thread = $this->threadRepository->findById($threadId);

        if (!$thread) {
            throw new \Exception("Thread not found: {$threadId}");
        }

        $this->logger->info('Replying to thread', [
            'thread_id' => $threadId,
            'subject' => $thread->subject
        ]);

        // Get original emails for threading headers
        $originalEmails = $this->emailRepository->findByThreadId($threadId);
        $latestEmail = $originalEmails->sortByDesc('sent_at')->first();

        if (!$latestEmail) {
            throw new \Exception("Thread has no emails: {$threadId}");
        }

        // Reply to the sender of the latest incoming mail; if the thread only
        // holds outgoing mails, to the recipients of the latest one.
        $latestIncoming = $originalEmails
            ->filter(fn ($e) => $e->direction !== 'outgoing')
            ->sortByDesc('sent_at')
            ->first();
        $to = $latestIncoming
            ? [['email' => $latestIncoming->from_email, 'name' => (string) $latestIncoming->from_name]]
            : array_values(array_filter((array) $latestEmail->to_addresses, 'is_array'));
        if ($to === []) {
            throw new \Exception("No reply recipient found in thread: {$threadId}");
        }
        $subject = self::replySubject((string) $thread->subject);
        $bodyHtml = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
        $smtp = $this->smtpFor($imapAccountId);
        $messageId = $this->generateMessageId($smtp);

        // Build references header
        $references = [];
        if ($latestEmail->in_reply_to) {
            $references[] = $latestEmail->in_reply_to;
        }
        $references[] = $latestEmail->message_id;

        // Connect to SMTP
        $this->smtpClient->connect($smtp);

        // Create reply message
        $message = new EmailMessage(
            subject: $subject,
            bodyText: $body,
            bodyHtml: $bodyHtml,
            // TODO: EMAIL_SIGNATURE - Add signature support for replies
            // - Same as sendEmail() but for reply context
            // - Consider quote formatting vs signature placement
            to: $to,
            attachments: $files?->forMessage() ?? [],
            inReplyTo: $latestEmail->message_id,
            references: $references,
            messageId: $messageId
        );

        // Send via SMTP
        $this->smtpClient->send($message);
        $this->smtpClient->disconnect();
        $this->storeInSentFolder($imapAccountId);

        // Save to database
        $email = new Email();
        $email->thread_id = $threadId;
        $email->imap_account_id = $imapAccountId;
        $email->message_id = $messageId;
        $email->in_reply_to = $latestEmail->message_id;
        $email->subject = $subject;
        $email->from_email = $smtp->fromEmail;
        $email->from_name = $smtp->fromName;
        $email->to_addresses = $to;
        $email->body_plain = $body;
        $email->body_html = $bodyHtml;
        $email->direction = 'outgoing';
        $email->sent_at = Carbon::now();
        
        $this->emailRepository->save($email);
        $this->storeAttachments($email, $files);

        $this->logger->info('Reply sent and saved', [
            'email_id' => $email->id,
            'thread_id' => $threadId
        ]);

        return $email;
    }

    /**
     * Forward thread
     * 
     * @param int $threadId Thread ID
     * @param array $recipients Forward recipients
     * @param string|null $note Optional note to prepend
     * @param int $imapAccountId IMAP account ID
     * @return Email Forwarded email
     */
    public function forwardThread(int $threadId, array $recipients, ?string $note, int $imapAccountId, ?OutgoingAttachments $files = null): Email
    {
        $thread = $this->threadRepository->findById($threadId);

        if (!$thread) {
            throw new \Exception("Thread not found: {$threadId}");
        }

        $this->logger->info('Forwarding thread', [
            'thread_id' => $threadId,
            'recipients' => count($recipients)
        ]);

        // Get all emails in thread
        $emails = $this->emailRepository->findByThreadId($threadId);

        // Build forwarded body
        $forwardedBody = $note ? $note . "\n\n---\n\n" : '';
        foreach ($emails as $email) {
            $forwardedBody .= "From: {$email->from_name} <{$email->from_email}>\n";
            $forwardedBody .= "Date: " . $email->sent_at->format('Y-m-d H:i') . "\n";
            $forwardedBody .= "Subject: {$email->subject}\n\n";
            $forwardedBody .= $email->body_plain . "\n\n---\n\n";
        }

        // Connect to SMTP
        $smtp = $this->smtpFor($imapAccountId);
        $this->smtpClient->connect($smtp);

        // Create forward message
        $messageId = $this->generateMessageId($smtp);

        $message = new EmailMessage(
            subject: "Fwd: " . $thread->subject,
            bodyText: $forwardedBody,
            bodyHtml: nl2br(htmlspecialchars($forwardedBody, ENT_QUOTES, 'UTF-8')),
            to: $this->parseRecipients($recipients),
            attachments: $files?->forMessage() ?? [],
            messageId: $messageId
        );

        // Send via SMTP
        $this->smtpClient->send($message);
        $this->smtpClient->disconnect();
        $this->storeInSentFolder($imapAccountId);

        // Save to database
        $email = new Email();
        $email->thread_id = $threadId;
        $email->imap_account_id = $imapAccountId;
        $email->message_id = $messageId;
        $email->subject = "Fwd: " . $thread->subject;
        $email->from_email = $smtp->fromEmail;
        $email->from_name = $smtp->fromName;
        $email->to_addresses = $this->parseRecipients($recipients);
        $email->body_plain = $forwardedBody;
        $email->body_html = nl2br(htmlspecialchars($forwardedBody, ENT_QUOTES, 'UTF-8'));
        $email->direction = 'outgoing';
        $email->sent_at = Carbon::now();
        
        $this->emailRepository->save($email);
        $this->storeAttachments($email, $files);

        $this->logger->info('Forward sent and saved', [
            'email_id' => $email->id,
            'thread_id' => $threadId
        ]);

        return $email;
    }

    /**
     * Parse recipients array
     */
    private function parseRecipients($recipients): array
    {
        if (is_string($recipients)) {
            return [['email' => $recipients, 'name' => '']];
        }

        return array_map(function($recipient) {
            if (is_string($recipient)) {
                return ['email' => $recipient, 'name' => ''];
            }
            return $recipient;
        }, $recipients);
    }

    /**
     * "Re: <subject>" without stacking prefixes ("Re: Re: ...", "Re: AW: ...").
     */
    public static function replySubject(string $subject): string
    {
        $base = preg_replace('/^(\s*(re|aw|antw|sv|vs)(\[\d+\])?\s*:\s*)+/iu', '', $subject) ?? $subject;

        return 'Re: ' . trim($base);
    }

    /**
     * Generate unique Message-ID
     */
    private function generateMessageId(?SmtpConfig $smtp = null): string
    {
        $from = ($smtp ?? $this->smtpConfig)->fromEmail;
        $domain = explode('@', $from)[1] ?? 'localhost';
        
        return '<' . uniqid('msg_', true) . '@' . $domain . '>';
    }
    
    /**
     * Create new thread for outgoing email
     * 
     * @param array $data Email data
     * @return Thread
     */
    private function createNewThreadForEmail(array $data): Thread
    {
        // Normalize subject (remove Re:, Fwd:, etc.)
        $subject = $data['subject'];
        $normalizedSubject = preg_replace('/^(Re|Fwd|Aw):\\s*/i', '', $subject);
        
        // Extract participants from recipients
        $participants = [];
        foreach ($this->parseRecipients($data['to']) as $recipient) {
            $participants[] = $recipient['email'];
        }
        
        $accountId = isset($data['imap_account_id']) ? (int) $data['imap_account_id'] : null;
        $smtp = $this->smtpFor($accountId);
        $isTeamMailbox = $accountId !== null
            && ImapAccount::where('id', $accountId)->where('is_shared', true)->exists();

        $thread = $this->threadRepository->create([
            'imap_account_id' => $isTeamMailbox ? $accountId : null,
            'subject' => $normalizedSubject,
            'participants' => $participants,
            'message_count' => 1,
            'status' => 'open',
            'last_message_at' => Carbon::now(),
            'sender_email' => $smtp->fromEmail,
            'sender_name' => $smtp->fromName
        ]);
        
        return $thread;
    }
    
    /**
     * Get signature for email
     * 
     * @param array $data Email data
     * @return string|null Signature content or null
     */
    private function getSignature(array $data): ?string
    {
        // Check if signature_id is provided
        if (isset($data['signature_id'])) {
            try {
                $signature = \CiInbox\App\Models\Signature::find($data['signature_id']);
                if ($signature) {
                    return $signature->content;
                }
            } catch (\Exception $e) {
                $this->logger->warning('Failed to load signature', [
                    'signature_id' => $data['signature_id'],
                    'error' => $e->getMessage()
                ]);
            }
        }
        
        // Try to load default signature for user
        if (isset($data['user_id'])) {
            try {
                $signature = \CiInbox\App\Models\Signature::where('user_id', $data['user_id'])
                    ->where('is_default', true)
                    ->first();
                if ($signature) {
                    $this->logger->debug('Using default signature', ['signature_id' => $signature->id]);
                    return $signature->content;
                }
            } catch (\Exception $e) {
                $this->logger->warning('Failed to load default signature', [
                    'user_id' => $data['user_id'],
                    'error' => $e->getMessage()
                ]);
            }
        }
        
        return null;
    }
}
