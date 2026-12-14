<?php
declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Repositories\ImapAccountRepositoryInterface;
use CiInbox\App\Repositories\EmailRepositoryInterface;
use CiInbox\App\Repositories\ThreadRepositoryInterface;
use CiInbox\App\Repositories\LabelRepositoryInterface;
use CiInbox\Modules\Imap\ImapClientInterface;
use CiInbox\Modules\Imap\ImapMessageInterface;
use CiInbox\Modules\Imap\Parser\EmailParserInterface;
use CiInbox\Modules\Imap\Parser\ParsedEmail;
use CiInbox\Modules\Imap\Manager\ThreadManagerInterface;
use CiInbox\Modules\Encryption\EncryptionInterface;
use Psr\Log\LoggerInterface;

/**
 * IMAP Sync Service
 * 
 * Business Logic für IMAP-Synchronisation: Accounts verbinden,
 * E-Mails abrufen, parsen, Threading und Auto-Labeling.
 */
class ImapSyncService
{
    /** IMAP keyword that marks messages already imported */
    public const SYNC_KEYWORD = 'CI-Synced';

    public function __construct(
        private ImapAccountRepositoryInterface $accountRepository,
        private EmailRepositoryInterface $emailRepository,
        private ThreadRepositoryInterface $threadRepository,
        private LabelRepositoryInterface $labelRepository,
        private ImapClientInterface $imapClient,
        private EmailParserInterface $emailParser,
        private ThreadManagerInterface $threadManager,
        private EncryptionInterface $encryptionService,
        private LoggerInterface $logger,
        private AttachmentStorage $attachmentStorage,
        private ?MailOAuthService $oauth = null,
        private ?BlockedSenderService $blockedSenders = null
    ) {}

    /**
     * Synchronisiert einen IMAP-Account: Verbindung herstellen, neue E-Mails
     * abrufen, parsen, Threading und Labels anwenden.
     *
     * @param int $accountId IMAP-Account-ID
     * @return array{account_id: int, email: string, new_emails: int, processed: int, failed: int, errors: array, duration: float}
     * @throws \RuntimeException Wenn Account nicht gefunden oder inaktiv
     * @throws \Exception Bei Verbindungs- oder Verarbeitungsfehlern
     */
    public function syncAccount(int $accountId): array
    {
        $startTime = microtime(true);

        $this->logger->info('IMAP sync started', [
            'account_id' => $accountId
        ]);

        // 1. Account laden und validieren
        $account = $this->accountRepository->find($accountId);
        if (!$account) {
            throw new \RuntimeException('Account not found', 404);
        }

        if (!$account->is_active) {
            throw new \RuntimeException('Account is inactive', 400);
        }

        // Personal accounts are transfer targets, never imported into the team inbox
        if (!$account->is_shared) {
            throw new \RuntimeException('Only the shared inbox account is imported', 400);
        }

        try {
            // 2. Passwort entschlüsseln bzw. OAuth2-Token holen
            $authentication = 'plain';
            if ($account->usesOAuth()) {
                if ($this->oauth === null) {
                    throw new \RuntimeException('OAuth2 not available');
                }
                $password = $this->oauth->accessToken($account);
                $authentication = 'oauth';
            } else {
                $password = $this->encryptionService->decrypt($account->imap_password_encrypted);
            }

            // 3. IMAP verbinden
            $ssl = in_array($account->imap_encryption, ['ssl', 'tls']);
            $connected = $this->imapClient->connect(
                $account->imap_host,
                $account->imap_port,
                $account->imap_username,
                $password,
                $ssl,
                $account->validate_cert ?? true,
                $authentication
            );

            if (!$connected) {
                throw new \Exception('Failed to connect to IMAP server');
            }

            $this->logger->debug('IMAP connected', [
                'account_id' => $accountId,
                'host' => $account->imap_host
            ]);

            // 4. Folder durchlaufen
            $folders = [$account->inbox_folder ?: 'INBOX'];
            $totalNewEmails = 0;
            $totalProcessed = 0;
            $totalRemaining = 0;
            $errors = [];

            foreach ($folders as $folder) {
                try {
                    $this->imapClient->selectFolder($folder);
                    $result = $this->fetchNewEmailsFromFolder($accountId, $folder);

                    $totalNewEmails += $result['new_emails'];
                    $totalRemaining += $result['remaining'];
                    $totalProcessed += $result['processed'];
                    $errors = array_merge($errors, $result['errors']);
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to sync folder', [
                        'account_id' => $accountId,
                        'folder' => $folder,
                        'error' => $e->getMessage()
                    ]);

                    $errors[] = [
                        'folder' => $folder,
                        'error' => $e->getMessage()
                    ];
                }
            }

            // 5. Disconnect
            $this->imapClient->disconnect();

            // 6. Last-Sync-Timestamp updaten
            $this->accountRepository->updateLastSync($accountId, null);

            $duration = microtime(true) - $startTime;

            $this->logger->info('[SUCCESS] IMAP sync completed', [
                'account_id' => $accountId,
                'new_emails' => $totalNewEmails,
                'processed' => $totalProcessed,
                'remaining' => $totalRemaining,
                'errors' => count($errors),
                'duration' => round($duration, 2)
            ]);

            return [
                'account_id' => $accountId,
                'email' => $account->email,
                'new_emails' => $totalNewEmails,
                'processed' => $totalProcessed,
                'remaining' => $totalRemaining,
                'failed' => count($errors),
                'errors' => $errors,
                'duration' => round($duration, 2)
            ];
        } catch (\Throwable $e) {
            $this->imapClient->disconnect();
            $duration = microtime(true) - $startTime;

            $this->logger->error('IMAP sync failed', [
                'account_id' => $accountId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            // Error in DB speichern
            $this->accountRepository->updateLastSync($accountId, $e->getMessage());

            throw $e;
        }
    }

    /**
     * Ruft neue E-Mails aus einem IMAP-Folder ab.
     *
     * Kandidaten = Nachrichten ohne IMAP-Keyword "CI-Synced" (Performance-
     * Filter; die DB bleibt Single Source of Truth über die Message-ID).
     * Pro Lauf höchstens IMAP_SYNC_BATCH (Default 50) Nachrichten, älteste
     * zuerst, damit ein Webcron-Aufruf auf Shared Hosting nicht in das
     * PHP-Zeitlimit läuft und Antworten nach ihrem Ursprung importiert werden.
     *
     * @return array{new_emails: int, processed: int, skipped: int, remaining: int, errors: array}
     */
    private function fetchNewEmailsFromFolder(int $accountId, string $folder): array
    {
        $batchSize = max(1, (int) (\CiInbox\Core\Env::get('IMAP_SYNC_BATCH', '50') ?? 50));

        try {
            $candidateUids = $this->imapClient->search('UNKEYWORD ' . self::SYNC_KEYWORD);
        } catch (\Throwable $e) {
            // Server without keyword search: fall back to the newest messages
            $this->logger->warning('Keyword search failed, falling back to newest messages', [
                'account_id' => $accountId,
                'folder' => $folder,
                'error' => $e->getMessage()
            ]);
            $candidateUids = array_map(
                fn (ImapMessageInterface $m) => $m->getUid(),
                $this->imapClient->getMessages($batchSize, false)
            );
            sort($candidateUids);
        }

        $batch = array_slice($candidateUids, 0, $batchSize);
        $remaining = max(0, count($candidateUids) - count($batch));

        if ($batch === []) {
            return ['new_emails' => 0, 'processed' => 0, 'skipped' => 0, 'remaining' => 0, 'errors' => []];
        }

        $messages = $this->imapClient->getMessagesByUids($batch);

        $processed = 0;
        $skipped = 0;
        $errors = [];
        $done = [];

        foreach ($messages as $imapMessage) {
            $uid = $imapMessage->getUid();
            try {
                if ($this->emailRepository->existsByMessageId($imapMessage->getMessageId())) {
                    $skipped++;
                    $done[] = $uid; // repair missing keyword
                    continue;
                }

                if ($this->processEmail($imapMessage, $accountId, $folder) === null) {
                    $skipped++; // blocked sender, marked so it is not fetched again
                } else {
                    $processed++;
                }
                $done[] = $uid;
            } catch (\Throwable $e) {
                // One broken mail must not stop the import of the others.
                // It keeps no keyword, so the next run retries it.
                $this->logger->error('Failed to process email', [
                    'account_id' => $accountId,
                    'folder' => $folder,
                    'uid' => $uid,
                    'error' => $e->getMessage(),
                    'file' => $e->getFile() . ':' . $e->getLine()
                ]);
                $errors[] = ['uid' => $uid, 'error' => $e->getMessage()];
            }
        }

        // Keyword AFTER the DB write (marker only, DB stays authoritative)
        if ($done !== [] && !$this->imapClient->addKeywordToMany($done, self::SYNC_KEYWORD)) {
            $this->logger->warning('Emails saved but CI-Synced keyword not set (server may not support keywords)', [
                'account_id' => $accountId,
                'folder' => $folder,
                'count' => count($done)
            ]);
        }

        $this->logger->info('Folder processing completed', [
            'account_id' => $accountId,
            'folder' => $folder,
            'fetched' => count($messages),
            'processed' => $processed,
            'skipped' => $skipped,
            'remaining' => $remaining,
            'errors' => count($errors)
        ]);

        return [
            'new_emails' => $processed,
            'processed' => $processed,
            'skipped' => $skipped,
            'remaining' => $remaining,
            'errors' => $errors
        ];
    }

    /**
     * Verarbeitet eine einzelne E-Mail: Parse → Thread → Store → Auto-Label
     *
     * @return int|null Gespeicherte Email-ID, null = Absender blockiert
     */
    private function processEmail(
        ImapMessageInterface $imapMessage,
        int $accountId,
        string $folder
    ): ?int {
        $parsedEmail = $this->emailParser->parseMessage($imapMessage);

        // Blocked sender ("digitales Hausrecht"): not imported, stays on the server
        $blockedBy = $this->blockedSenders?->match((string) ($parsedEmail->from['email'] ?? ''));
        if ($blockedBy !== null) {
            $this->blockedSenders->recordHit($blockedBy);
            $this->logger->info('Mail from blocked sender not imported', [
                'account_id' => $accountId,
                'pattern' => $blockedBy,
            ]);
            return null;
        }

        $threadId = $this->findOrCreateThread($parsedEmail, $accountId);

        $attachments = array_map(
            fn ($attachment) => [
                'filename' => $attachment->filename,
                'mime_type' => $attachment->mimeType,
                'size' => $attachment->size,
                'content_id' => $attachment->contentId,
                'is_inline' => $attachment->isInline,
            ],
            $parsedEmail->attachments
        );

        $email = $this->emailRepository->create([
            'imap_account_id' => $accountId,
            'thread_id' => $threadId,
            'message_id' => $parsedEmail->messageId,
            'in_reply_to' => $parsedEmail->threadingInfo->inReplyTo,
            'subject' => mb_substr($parsedEmail->subject, 0, 500),
            'from_email' => $parsedEmail->from['email'] !== '' ? $parsedEmail->from['email'] : 'unknown@localhost',
            'from_name' => $parsedEmail->from['name'] !== '' ? $parsedEmail->from['name'] : null,
            'to_addresses' => $parsedEmail->to,
            'cc_addresses' => $parsedEmail->cc !== [] ? $parsedEmail->cc : null,
            'sent_at' => $parsedEmail->date,
            'body_plain' => $parsedEmail->bodyText,
            'body_html' => $parsedEmail->bodyHtml,
            'has_attachments' => $attachments !== [],
            'attachment_metadata' => $attachments !== [] ? $attachments : null,
            'direction' => 'incoming',
            'is_read' => false
        ]);

        // Attachment contents go to disk, the metadata says what was stored
        if ($parsedEmail->attachments !== []) {
            foreach ($parsedEmail->attachments as $index => $attachment) {
                $attachments[$index]['stored'] = $this->attachmentStorage->store($email->id, $index, $attachment->content);
            }
            $email->attachment_metadata = $attachments;
            $email->save();
        }

        $this->logger->debug('Email stored', [
            'email_id' => $email->id,
            'thread_id' => $threadId,
            'subject' => mb_substr($parsedEmail->subject, 0, 50)
        ]);

        $this->updateThreadMetadata($threadId);
        $this->autoAssignLabels($threadId, $folder);

        return $email->id;
    }

    /**
     * Thread-Zuordnung:
     * 1. In-Reply-To/References verweisen auf eine gespeicherte Nachricht
     *    (auch eigene, über die App gesendete Antworten).
     * 2. Gleicher Betreff (ohne Re:/AW:/WG:) innerhalb von 30 Tagen.
     * 3. Sonst neuer Thread.
     */
    private function findOrCreateThread(ParsedEmail $parsedEmail, int $accountId): int
    {
        $referenced = array_filter(array_merge(
            [$parsedEmail->threadingInfo->inReplyTo],
            array_reverse($parsedEmail->threadingInfo->references)
        ));

        if ($referenced !== []) {
            $threadId = $this->emailRepository->findThreadIdByMessageIds($referenced);
            if ($threadId !== null) {
                $this->logger->debug('Thread found via message references', ['thread_id' => $threadId]);
                return $threadId;
            }
        }

        $threadId = $this->threadRepository->findBySubjectAndTimeWindow(
            $parsedEmail->subject,
            $parsedEmail->date,
            30,
            $accountId
        );

        if ($threadId) {
            $this->logger->debug('Thread found via subject', ['thread_id' => $threadId]);
            return $threadId;
        }

        $thread = $this->threadRepository->create([
            'imap_account_id' => $accountId,
            'subject' => mb_substr($parsedEmail->subject, 0, 500),
            'sender_email' => $parsedEmail->from['email'] ?: null,
            'sender_name' => $parsedEmail->from['name'] ?: null,
            'participants' => array_values(array_filter([$parsedEmail->from['email']])),
            'status' => 'open',
            'last_message_at' => $parsedEmail->date,
            'message_count' => 0
        ]);

        $this->logger->debug('Created new thread', [
            'thread_id' => $thread->id,
            'subject' => mb_substr($parsedEmail->subject, 0, 50)
        ]);

        return $thread->id;
    }

    /**
     * Aktualisiert Thread-Metadaten: Anzahl, letzte Aktivität, Vorschau,
     * Anhänge, Beteiligte. (Den Status setzt der EmailObserver über
     * ThreadStatusService, z.B. Wiedereröffnen erledigter Threads.)
     */
    private function updateThreadMetadata(int $threadId): void
    {
        $thread = $this->threadRepository->find($threadId);
        if (!$thread) {
            return;
        }

        $emails = $this->emailRepository->findByThreadId($threadId);
        $latest = $emails->sortByDesc('sent_at')->first();

        // Own addresses (team mailboxes, sender of our replies) are not
        // participants: the list should show who we are talking to.
        $own = $this->ownAddresses();
        $participants = [];
        foreach ($emails as $email) {
            if ($email->direction !== 'incoming' && $email->from_email) {
                $own[] = strtolower($email->from_email);
            }
        }
        foreach ($emails as $email) {
            if ($email->direction === 'incoming' && $email->from_email) {
                $participants[] = strtolower($email->from_email);
            }
            foreach ((array) $email->to_addresses as $to) {
                if (is_array($to) && !empty($to['email'])) {
                    $participants[] = strtolower($to['email']);
                }
            }
        }
        $participants = array_diff($participants, $own);

        $thread->message_count = $emails->count();
        $thread->has_attachments = $emails->contains(fn ($e) => (bool) $e->has_attachments);
        $thread->participants = array_values(array_unique($participants));

        if ($latest) {
            $thread->last_message_at = $latest->sent_at;
            $thread->preview = self::preview($latest->body_plain, $latest->body_html);
        }

        $thread->save();
    }

    /** @var string[]|null */
    private ?array $ownAddressCache = null;

    /**
     * Addresses of the team mailboxes (lower case).
     *
     * @return string[]
     */
    private function ownAddresses(): array
    {
        if ($this->ownAddressCache === null) {
            $this->ownAddressCache = \CiInbox\App\Models\ImapAccount::where('is_shared', true)
                ->pluck('email')
                ->filter()
                ->map(fn ($e) => strtolower((string) $e))
                ->values()
                ->all();
        }

        return $this->ownAddressCache;
    }

    private static function preview(?string $text, ?string $html): string
    {
        $source = $text !== null && trim($text) !== ''
            ? $text
            : html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $source = trim(preg_replace('/\s+/u', ' ', $source) ?? '');

        return mb_strlen($source) > 200 ? mb_substr($source, 0, 197) . '...' : $source;
    }

    /**
     * Weist einem Thread automatisch ein Label basierend auf dem IMAP-Folder zu.
     *
     * @param int $threadId
     * @param string $folder IMAP-Ordner-Name
     */
    private function autoAssignLabels(int $threadId, string $folder): void
    {
        // Map IMAP folder to system label
        $folderLabelMap = [
            'INBOX' => 'Inbox',
            'Sent' => 'Sent',
            'Drafts' => 'Draft',
            'Trash' => 'Trash',
            'Spam' => 'Spam',
        ];

        $labelName = $folderLabelMap[$folder] ?? null;
        if (!$labelName) {
            return;
        }

        // Label suchen
        $label = $this->labelRepository->findByName($labelName);
        if (!$label) {
            $this->logger->warning('Label not found for auto-assignment', [
                'label' => $labelName,
                'folder' => $folder
            ]);
            return;
        }

        // Thread-Label-Assignment (prevent duplicates)
        $thread = $this->threadRepository->find($threadId);
        if (!$thread->labels()->where('label_id', $label->id)->exists()) {
            $thread->labels()->attach($label->id);

            $this->logger->debug('Auto-assigned label', [
                'thread_id' => $threadId,
                'label' => $labelName,
                'folder' => $folder
            ]);
        }
    }
}
