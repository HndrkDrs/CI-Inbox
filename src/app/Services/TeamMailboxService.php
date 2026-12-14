<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Models\Thread;
use CiInbox\App\Models\User;
use CiInbox\Modules\Encryption\EncryptionInterface;
use CiInbox\Modules\Imap\ImapClientInterface;
use Psr\Log\LoggerInterface;

/**
 * Team mailboxes (imap_accounts with is_shared = 1): Admin > Team-Postfächer.
 *
 * Each mailbox has IMAP access (password or OAuth2), an optional own SMTP
 * server (otherwise the global one from Admin > SMTP) and an optional list
 * of users who see it (empty = everyone, see MailboxAccess).
 */
class TeamMailboxService
{
    /** OAuth2 providers: fixed servers, the admin only enters the address */
    public const OAUTH_SERVERS = [
        'microsoft' => ['imap_host' => 'outlook.office365.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.office365.com', 'smtp_port' => 587, 'smtp_encryption' => 'tls'],
        'google' => ['imap_host' => 'imap.gmail.com', 'imap_port' => 993, 'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.gmail.com', 'smtp_port' => 587, 'smtp_encryption' => 'tls'],
    ];

    /**
     * @param \Closure(): ImapClientInterface $imapClientFactory
     */
    public function __construct(
        private EncryptionInterface $encryption,
        private LoggerInterface $logger,
        private \Closure $imapClientFactory,
        private ?MailOAuthService $oauth = null
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        return ImapAccount::where('is_shared', true)
            ->with('members:id')
            ->orderBy('id')
            ->get()
            ->map(fn (ImapAccount $a) => $this->present($a))
            ->all();
    }

    public function get(int $id): ?array
    {
        $account = $this->find($id);

        return $account ? $this->present($account) : null;
    }

    /**
     * Create (id null) or update a team mailbox.
     *
     * @param array<string, mixed> $data
     */
    public function save(?int $id, array $data, int $adminId): array
    {
        $account = $id !== null ? $this->find($id) : null;
        if ($id !== null && $account === null) {
            throw new \InvalidArgumentException('Postfach nicht gefunden');
        }

        $email = trim((string) ($data['email'] ?? ($account->email ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Bitte eine gültige E-Mail-Adresse angeben');
        }

        $authType = (string) ($data['auth_type'] ?? ($account->auth_type ?? 'password'));
        if (!in_array($authType, ['password', 'oauth'], true)) {
            throw new \InvalidArgumentException('Unbekannte Anmeldeart');
        }

        $values = [
            'email' => $email,
            'name' => trim((string) ($data['name'] ?? ($account->name ?? ''))) ?: null,
            'inbox_folder' => trim((string) ($data['inbox_folder'] ?? ($account->inbox_folder ?? ''))) ?: 'INBOX',
            'validate_cert' => filter_var($data['validate_cert'] ?? ($account->validate_cert ?? true), FILTER_VALIDATE_BOOLEAN),
            'is_active' => filter_var($data['is_active'] ?? ($account->is_active ?? true), FILTER_VALIDATE_BOOLEAN),
            'auth_type' => $authType,
            'is_shared' => true,
            'save_to_sent' => filter_var($data['save_to_sent'] ?? ($account->save_to_sent ?? true), FILTER_VALIDATE_BOOLEAN),
        ];

        if ($authType === 'oauth') {
            $provider = (string) ($data['oauth_provider'] ?? ($account->oauth_provider ?? ''));
            if (!isset(self::OAUTH_SERVERS[$provider])) {
                throw new \InvalidArgumentException('Bitte Microsoft 365 oder Google wählen');
            }
            $servers = self::OAUTH_SERVERS[$provider];
            $values += [
                'oauth_provider' => $provider,
                'imap_host' => $servers['imap_host'],
                'imap_port' => $servers['imap_port'],
                'imap_encryption' => $servers['imap_encryption'],
                'imap_username' => $email,
                'smtp_host' => null,
                'smtp_port' => null,
                'smtp_encryption' => null,
                'smtp_username' => null,
                'smtp_password_encrypted' => null,
            ];
            if ($account !== null && ($account->oauth_provider !== $provider || $account->email !== $email)) {
                // Other account: the old sign-in is no longer valid
                $values += $this->clearedTokens();
            }
        } else {
            $host = trim((string) ($data['imap_host'] ?? ($account->imap_host ?? '')));
            $username = trim((string) ($data['imap_username'] ?? ($account->imap_username ?? ''))) ?: $email;
            $encryption = (string) ($data['imap_encryption'] ?? ($account->imap_encryption ?? 'ssl'));
            if ($host === '') {
                throw new \InvalidArgumentException('IMAP-Server fehlt');
            }
            if (!in_array($encryption, ['ssl', 'tls', 'none'], true)) {
                throw new \InvalidArgumentException('Verschlüsselung muss ssl, tls oder none sein');
            }
            $values += [
                'imap_host' => $host,
                'imap_port' => (int) ($data['imap_port'] ?? ($account->imap_port ?? 993)) ?: 993,
                'imap_encryption' => $encryption,
                'imap_username' => $username,
                'oauth_provider' => null,
            ] + $this->clearedTokens();
            if (!empty($data['imap_password'])) {
                $values['imap_password_encrypted'] = $this->encryption->encrypt((string) $data['imap_password']);
            } elseif ($account === null || empty($account->imap_password_encrypted)) {
                throw new \InvalidArgumentException('IMAP-Passwort fehlt');
            }

            // Own SMTP server (optional): empty host = global SMTP settings
            $smtpHost = trim((string) ($data['smtp_host'] ?? ($account->smtp_host ?? '')));
            $values['smtp_host'] = $smtpHost !== '' ? $smtpHost : null;
            $values['smtp_port'] = $smtpHost !== '' ? ((int) ($data['smtp_port'] ?? ($account->smtp_port ?? 587)) ?: 587) : null;
            $smtpEncryption = (string) ($data['smtp_encryption'] ?? ($account->smtp_encryption ?? 'tls'));
            $values['smtp_encryption'] = $smtpHost !== '' ? (in_array($smtpEncryption, ['ssl', 'tls', 'none'], true) ? $smtpEncryption : 'tls') : null;
            $values['smtp_username'] = $smtpHost !== '' ? (trim((string) ($data['smtp_username'] ?? ($account->smtp_username ?? ''))) ?: null) : null;
            if ($smtpHost === '') {
                $values['smtp_password_encrypted'] = null;
            } elseif (!empty($data['smtp_password'])) {
                $values['smtp_password_encrypted'] = $this->encryption->encrypt((string) $data['smtp_password']);
            }
        }

        if ($account === null) {
            $values['user_id'] = $adminId;
            $values['imap_password_encrypted'] = $values['imap_password_encrypted'] ?? '';
            $values['is_default'] = !ImapAccount::where('is_shared', true)->exists();
            $account = ImapAccount::create($values);
        } else {
            $account->fill($values)->save();
        }

        if (array_key_exists('user_ids', $data)) {
            $this->setMembers($account, (array) $data['user_ids']);
        }

        $this->logger->info('Team mailbox saved', ['id' => $account->id, 'email' => $email, 'auth' => $authType]);

        return $this->present($account->fresh(['members']) ?? $account);
    }

    /**
     * Delete a mailbox. Only without conversations: otherwise those would
     * suddenly be visible to everyone. Deactivate it instead.
     */
    public function delete(int $id): void
    {
        $account = $this->find($id);
        if ($account === null) {
            throw new \InvalidArgumentException('Postfach nicht gefunden');
        }
        if (Thread::where('imap_account_id', $id)->exists()) {
            throw new \RuntimeException('Das Postfach enthält Konversationen. Bitte deaktivieren statt löschen.');
        }
        $account->members()->detach();
        $account->delete();
        $this->logger->info('Team mailbox deleted', ['id' => $id]);
    }

    /**
     * Try to log in to the mailbox with the stored credentials.
     *
     * @return array{success: bool, message: string, folders?: string[]}
     */
    public function test(int $id): array
    {
        $account = $this->find($id);
        if ($account === null) {
            return ['success' => false, 'message' => 'Postfach nicht gefunden'];
        }

        try {
            [$secret, $authentication] = $this->credentials($account);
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
            $folders = $client->getFolders();
            $client->disconnect();

            return ['success' => true, 'message' => 'Verbindung erfolgreich', 'folders' => $folders];
        } catch (\Throwable $e) {
            $this->logger->warning('Team mailbox test failed', ['id' => $id, 'error' => $e->getMessage()]);

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Secret and IMAP authentication mode for the mailbox:
     * [password, 'plain'] or [access token, 'oauth'].
     *
     * @return array{0: string, 1: string}
     */
    public function credentials(ImapAccount $account): array
    {
        if ($account->usesOAuth()) {
            if ($this->oauth === null) {
                throw new \RuntimeException('OAuth2 ist nicht verfügbar');
            }

            return [$this->oauth->accessToken($account), 'oauth'];
        }

        return [$this->encryption->decrypt((string) $account->imap_password_encrypted), 'plain'];
    }

    /**
     * @param array<int|string> $userIds
     */
    private function setMembers(ImapAccount $account, array $userIds): void
    {
        $ids = User::whereIn('id', array_map('intval', $userIds))->pluck('id')->all();
        $account->members()->sync($ids);
    }

    private function find(int $id): ?ImapAccount
    {
        return ImapAccount::where('id', $id)->where('is_shared', true)->first();
    }

    /**
     * @return array<string, null>
     */
    private function clearedTokens(): array
    {
        return [
            'oauth_refresh_token_encrypted' => null,
            'oauth_access_token_encrypted' => null,
            'oauth_expires_at' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ImapAccount $a): array
    {
        return [
            'id' => (int) $a->id,
            'name' => $a->name,
            'label' => $a->label(),
            'email' => $a->email,
            'is_active' => (bool) $a->is_active,
            'auth_type' => $a->auth_type ?: 'password',
            'oauth_provider' => $a->oauth_provider,
            'oauth_connected' => !empty($a->oauth_refresh_token_encrypted),
            'imap_host' => $a->imap_host,
            'imap_port' => (int) $a->imap_port,
            'imap_encryption' => $a->imap_encryption,
            'imap_username' => $a->imap_username,
            'has_password' => !empty($a->imap_password_encrypted),
            'inbox_folder' => $a->inbox_folder ?: 'INBOX',
            'validate_cert' => (bool) ($a->validate_cert ?? true),
            'smtp_host' => $a->smtp_host,
            'smtp_port' => $a->smtp_port,
            'smtp_encryption' => $a->smtp_encryption,
            'smtp_username' => $a->smtp_username,
            'has_smtp_password' => !empty($a->smtp_password_encrypted),
            'save_to_sent' => (bool) ($a->save_to_sent ?? true),
            'sent_folder' => $a->sent_folder,
            'last_sync_at' => $a->last_sync_at?->toIso8601String(),
            'last_error' => $a->last_error,
            'user_ids' => $a->members->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }
}
