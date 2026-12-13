<?php

namespace CiInbox\App\Services;

use CiInbox\App\Repositories\SystemSettingRepositoryInterface;
use CiInbox\App\Repositories\ImapAccountRepositoryInterface;
use CiInbox\Modules\Encryption\EncryptionInterface;
use CiInbox\Modules\Imap\ImapClientInterface;
use CiInbox\Modules\Smtp\PHPMailerSmtpClient;
use CiInbox\Modules\Smtp\SmtpConfig;
use CiInbox\Modules\Logger\LoggerInterface;

/**
 * SystemSettings Service
 * 
 * Business logic for system-wide configuration management.
 */
class SystemSettingsService
{
    /**
     * @param \Closure(): ImapClientInterface $imapClientFactory Lazy: only
     *        the connection test needs an IMAP client.
     */
    public function __construct(
        private SystemSettingRepositoryInterface $repository,
        private LoggerInterface $logger,
        private ?\Closure $imapClientFactory = null,
        private ?ImapAccountRepositoryInterface $accounts = null,
        private ?EncryptionInterface $encryption = null
    ) {}

    /**
     * IMAP settings = the shared team inbox account (imap_accounts row with
     * is_shared = 1), the same record the webcron import uses.
     * The password is never returned.
     */
    public function getImapConfig(): array
    {
        $account = $this->accounts?->findShared();

        return [
            'host' => $account->imap_host ?? '',
            'port' => (int) ($account->imap_port ?? 993),
            'encryption' => $account->imap_encryption ?? 'ssl',
            'ssl' => in_array($account->imap_encryption ?? 'ssl', ['ssl', 'tls'], true),
            'username' => $account->imap_username ?? '',
            'email' => $account->email ?? '',
            'inbox_folder' => $account->inbox_folder ?? 'INBOX',
            'validate_cert' => (bool) ($account->validate_cert ?? true),
            'has_password' => !empty($account?->imap_password_encrypted),
            'is_active' => (bool) ($account->is_active ?? false),
            'last_sync_at' => $account?->last_sync_at?->toIso8601String(),
            'last_error' => $account->last_error ?? null,
            'configured' => $account !== null && $account->imap_host !== '' && $account->imap_username !== '',
        ];
    }

    /**
     * Create or update the shared inbox account.
     *
     * @param int|null $userId owner for a newly created account (current admin)
     */
    public function updateImapConfig(array $config, ?int $userId = null): array
    {
        if ($this->accounts === null || $this->encryption === null) {
            throw new \RuntimeException('IMAP account storage not available');
        }

        $host = trim((string) ($config['host'] ?? ''));
        $username = trim((string) ($config['username'] ?? ''));
        if ($host === '' || $username === '') {
            throw new \InvalidArgumentException('Host and username are required');
        }

        $encryption = (string) ($config['encryption'] ?? (($config['ssl'] ?? true) ? 'ssl' : 'none'));
        if (!in_array($encryption, ['ssl', 'tls', 'none'], true)) {
            throw new \InvalidArgumentException('Encryption must be ssl, tls or none');
        }

        $data = [
            'imap_host' => $host,
            'imap_port' => (int) ($config['port'] ?? 993) ?: 993,
            'imap_username' => $username,
            'imap_encryption' => $encryption,
            'inbox_folder' => trim((string) ($config['inbox_folder'] ?? '')) ?: 'INBOX',
            'validate_cert' => filter_var($config['validate_cert'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'is_active' => true,
            'is_shared' => true,
        ];
        if (!empty($config['email']) || str_contains($username, '@')) {
            $data['email'] = (string) ($config['email'] ?? $username);
        }
        if (!empty($config['password'])) {
            $data['imap_password_encrypted'] = $this->encryption->encrypt((string) $config['password']);
        }

        $account = $this->accounts->findShared();
        if ($account !== null) {
            $this->accounts->update($account->id, $data);
        } else {
            if (empty($data['imap_password_encrypted'])) {
                throw new \InvalidArgumentException('Password is required for a new account');
            }
            $data['user_id'] = $userId ?? 0;
            $data['email'] = $data['email'] ?? $username;
            $data['is_default'] = true;
            $this->accounts->create($data);
        }

        $this->logger->info('[SUCCESS] Shared inbox IMAP account saved', [
            'host' => $host,
            'username' => $username,
        ]);

        return $this->getImapConfig();
    }

    /**
     * Test an IMAP connection with the given settings; a missing password
     * falls back to the stored one of the shared account.
     */
    public function testImapConnection(?array $config = null): array
    {
        $stored = $this->getImapConfig();
        $config = array_merge($stored, array_filter($config ?? [], fn ($v) => $v !== null && $v !== ''));

        try {
            $password = (string) ($config['password'] ?? '');
            if ($password === '') {
                $account = $this->accounts?->findShared();
                if ($account !== null && $this->encryption !== null && !empty($account->imap_password_encrypted)) {
                    $password = $this->encryption->decrypt($account->imap_password_encrypted);
                }
            }

            $this->logger->info('Testing IMAP connection', [
                'host' => $config['host'],
                'port' => $config['port']
            ]);

            if ($this->imapClientFactory === null) {
                throw new \RuntimeException('IMAP client not available');
            }
            $ssl = isset($config['encryption'])
                ? in_array($config['encryption'], ['ssl', 'tls'], true)
                : (bool) ($config['ssl'] ?? true);

            $imapClient = ($this->imapClientFactory)();
            $imapClient->connect(
                (string) $config['host'],
                (int) $config['port'],
                (string) $config['username'],
                $password,
                $ssl,
                filter_var($config['validate_cert'] ?? true, FILTER_VALIDATE_BOOLEAN)
            );
            $folders = $imapClient->getFolders();
            $imapClient->disconnect();

            $this->logger->info('[SUCCESS] IMAP connection successful', [
                'host' => $config['host'],
                'folders_found' => count($folders)
            ]);

            return [
                'success' => true,
                'message' => 'Connection successful',
                'folders' => $folders
            ];

        } catch (\Throwable $e) {
            $this->logger->error('IMAP connection failed', [
                'host' => $config['host'] ?? 'unknown',
                'exception' => $e->getMessage()
            ]);

            return [
                'success' => false,
                'message' => 'Connection failed: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Get SMTP configuration
     */
    public function getSmtpConfig(): array
    {
        try {
            $config = $this->repository->getByPrefix('smtp.');
            
            $this->logger->info('SMTP config retrieved');
            
            return [
                'host' => $config['host'] ?? '',
                'port' => $config['port'] ?? 587,
                'ssl' => $config['ssl'] ?? true,
                'auth' => $config['auth'] ?? true,
                'username' => $config['username'] ?? '',
                'password' => $config['password'] ?? '',
                'from_name' => $config['from_name'] ?? 'CI-Inbox',
                'from_email' => $config['from_email'] ?? '',
                'configured' => !empty($config['host']) && !empty($config['from_email'])
            ];
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to get SMTP config', [
                'exception' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Update SMTP configuration
     */
    public function updateSmtpConfig(array $config): array
    {
        try {
            $settings = [
                'smtp.host' => $config['host'] ?? '',
                'smtp.port' => $config['port'] ?? 587,
                'smtp.ssl' => $config['ssl'] ?? true,
                'smtp.auth' => $config['auth'] ?? true,
                'smtp.username' => $config['username'] ?? '',
                'smtp.from_name' => $config['from_name'] ?? 'CI-Inbox',
                'smtp.from_email' => $config['from_email'] ?? '',
            ];
            
            // Only update password if provided
            if (!empty($config['password'])) {
                $settings['smtp.password'] = $config['password'];
            }
            
            $this->repository->updateMultiple($settings);
            
            $this->logger->info('[SUCCESS] SMTP config updated', [
                'host' => $config['host'],
                'from_email' => $config['from_email']
            ]);
            
            return $this->getSmtpConfig();
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to update SMTP config', [
                'exception' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Test SMTP connection
     */
    public function testSmtpConnection(array $config = null, string $testEmail = null): array
    {
        try {
            // Use provided config or fetch from database
            if ($config === null) {
                $config = $this->getSmtpConfig();
            }
            
            $this->logger->info('Testing SMTP connection', [
                'host' => $config['host'],
                'port' => $config['port']
            ]);
            
            // Create SmtpConfig object
            $smtpConfig = new SmtpConfig(
                host: $config['host'],
                port: (int)$config['port'],
                encryption: $config['ssl'] ? 'ssl' : null,
                username: $config['username'],
                password: $config['password'],
                fromName: $config['from_name'],
                fromEmail: $config['from_email']
            );
            
            // Create and connect SMTP client
            $smtpClient = new PHPMailerSmtpClient($this->logger);
            $smtpClient->connect($smtpConfig);
            
            // If test email provided, send test message
            if ($testEmail) {
                $testMessage = new \CiInbox\Modules\Smtp\EmailMessage(
                    subject: 'CI-Inbox SMTP Test',
                    bodyText: 'This is a test email from CI-Inbox. If you receive this, SMTP is configured correctly.',
                    bodyHtml: '<p>This is a test email from CI-Inbox. If you receive this, SMTP is configured correctly.</p>',
                    to: [['email' => $testEmail, 'name' => '']]
                );
                
                $smtpClient->send($testMessage);
                
                $message = 'Test email sent successfully to ' . $testEmail;
            } else {
                // Just test connection without sending
                $message = 'SMTP connection successful';
            }
            
            $smtpClient->disconnect();
            
            $this->logger->info('[SUCCESS] SMTP connection successful', [
                'host' => $config['host'],
                'test_email_sent' => !empty($testEmail)
            ]);
            
            return [
                'success' => true,
                'message' => $message
            ];
            
        } catch (\Exception $e) {
            $this->logger->error('SMTP connection failed', [
                'host' => $config['host'] ?? 'unknown',
                'exception' => $e->getMessage()
            ]);
            
            return [
                'success' => false,
                'message' => 'Connection failed: ' . $e->getMessage()
            ];
        }
    }
    
    /**
     * Get all settings (admin view)
     */
    public function getAllSettings(): array
    {
        try {
            return $this->repository->getAll();
        } catch (\Exception $e) {
            $this->logger->error('Failed to get all settings', [
                'exception' => $e->getMessage()
            ]);
            throw $e;
        }
    }
}
