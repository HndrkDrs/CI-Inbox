<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\Modules\Imap\ImapClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Puts mails sent from CI-Inbox into the team mailbox's sent folder, so
 * they also show up in Thunderbird/Outlook/webmail.
 *
 * Not for Microsoft 365 and Google: their SMTP servers already store sent
 * mail, an extra copy would be a duplicate. A failure never fails the
 * sending; it is logged and returned.
 */
class SentFolderService
{
    /**
     * @param \Closure(): ImapClientInterface $imapClientFactory
     */
    public function __construct(
        private TeamMailboxService $mailboxes,
        private \Closure $imapClientFactory,
        private LoggerInterface $logger
    ) {}

    /**
     * @return string|null error message, null if stored or not needed
     */
    public function store(?int $accountId, ?string $mime): ?string
    {
        if ($accountId === null || $mime === null || $mime === '') {
            return null;
        }
        $account = ImapAccount::where('id', $accountId)->where('is_shared', true)->first();
        if ($account === null || !$account->save_to_sent || $account->usesOAuth()) {
            return null;
        }

        $client = null;
        try {
            [$secret, $authentication] = $this->mailboxes->credentials($account);
            $client = ($this->imapClientFactory)();
            $client->connect(
                (string) $account->imap_host,
                (int) $account->imap_port,
                (string) $account->imap_username,
                $secret,
                in_array($account->imap_encryption, ['ssl', 'tls'], true),
                (bool) ($account->validate_cert ?? true),
                $authentication
            );

            $folder = $account->sent_folder ?: $client->findSentFolder();
            if ($folder === null) {
                throw new \RuntimeException('Kein Gesendet-Ordner gefunden');
            }
            $client->appendMessage($folder, $mime, ['\\Seen']);

            if ($account->sent_folder !== $folder) {
                $account->sent_folder = $folder;
                $account->save();
            }
            $this->logger->info('Sent mail stored in sent folder', ['account_id' => $accountId, 'folder' => $folder]);

            return null;
        } catch (\Throwable $e) {
            // A stored folder may have been renamed: detect again next time
            if ($account->sent_folder !== null) {
                $account->sent_folder = null;
                $account->save();
            }
            $this->logger->warning('Could not store sent mail in sent folder', [
                'account_id' => $accountId,
                'error' => $e->getMessage(),
            ]);

            return $e->getMessage();
        } finally {
            try {
                $client?->disconnect();
            } catch (\Throwable) {
                // ignore
            }
        }
    }
}
