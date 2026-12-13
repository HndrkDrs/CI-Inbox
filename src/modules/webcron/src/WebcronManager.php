<?php
declare(strict_types=1);

namespace CiInbox\Modules\Webcron;

use CiInbox\App\Repositories\ImapAccountRepository;
use CiInbox\App\Services\AttachmentStorage;
use CiInbox\App\Services\ImapSyncService;
use CiInbox\Modules\Webcron\Exceptions\WebcronException;
use Psr\Log\LoggerInterface;

/**
 * Webcron Manager
 * 
 * Orchestrates the polling job: IMAP sync of every active account,
 * auto-archiving and a periodic integrity check.
 *
 * A file lock (data/webcron.lock) keeps overlapping webcron calls from
 * importing the same mails twice.
 */
class WebcronManager implements WebcronManagerInterface
{
    /** @var array|null Cached last job result */
    private static ?array $lastJobResult = null;
    
    /** @var resource|null Handle of the held job lock */
    private $lockHandle = null;

    private ImapAccountRepository $accountRepository;
    private ImapSyncService $syncService;
    private AttachmentStorage $attachmentStorage;
    private LoggerInterface $logger;
    private array $config;
    private string $apiBaseUrl;
    private string $lockFile;

    public function __construct(
        ImapAccountRepository $accountRepository,
        ImapSyncService $syncService,
        AttachmentStorage $attachmentStorage,
        LoggerInterface $logger,
        array $config = []
    ) {
        $this->accountRepository = $accountRepository;
        $this->syncService = $syncService;
        $this->attachmentStorage = $attachmentStorage;
        $this->logger = $logger;
        $this->config = $config;

        // Only used by testSetup() (health check of the public URL)
        $this->apiBaseUrl = $config['api_base_url'] ?? 'http://ci-inbox.local';
        $this->lockFile = $config['lock_file'] ?? dirname(__DIR__, 4) . '/data/webcron.lock';
    }

    private function acquireLock(): bool
    {
        $dir = dirname($this->lockFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            // No writable data dir: run without lock rather than not at all
            $this->logger->warning('Webcron lock file not writable', ['file' => $this->lockFile]);
            return true;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }

        $this->lockHandle = $handle;
        return true;
    }

    private function releaseLock(): void
    {
        if ($this->lockHandle !== null) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }

    /**
     * True once per hour (marker file next to the lock file).
     */
    private function dueHourly(): bool
    {
        $marker = dirname($this->lockFile) . '/webcron-hourly.stamp';
        $last = is_file($marker) ? (int) @filemtime($marker) : 0;
        if ($last > time() - 3600) {
            return false;
        }
        @touch($marker);

        return true;
    }

    private function isLocked(): bool
    {
        if ($this->lockHandle !== null) {
            return true;
        }
        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return !$free;
    }
    
    /**
     * {@inheritdoc}
     */
    public function runPollingJob(): array
    {
        $startTime = microtime(true);
        
        if (!$this->acquireLock()) {
            $this->logger->warning('Polling job already running (locked)');
            throw WebcronException::jobAlreadyRunning();
        }
        
        try {
            $this->logger->info('Webcron polling job started');
            
            // Get all active accounts
            $accounts = $this->accountRepository->getActiveSharedAccounts();
            
            if (empty($accounts)) {
                $this->logger->warning('No active IMAP accounts found');
                throw WebcronException::noActiveAccounts();
            }
            
            $this->logger->info('Polling accounts', [
                'count' => count($accounts)
            ]);
            
            $results = [
                'accounts_processed' => 0,
                'emails_fetched' => 0,
                'errors' => []
            ];
            
            foreach ($accounts as $account) {
                try {
                    $syncResult = $this->pollAccount($account->id);
                    
                    if ($syncResult['success']) {
                        $results['accounts_processed']++;
                        $results['emails_fetched'] += $syncResult['data']['processed'] ?? 0;
                        $results['emails_remaining'] = ($results['emails_remaining'] ?? 0)
                            + ($syncResult['data']['remaining'] ?? 0);
                    } else {
                        $results['errors'][] = [
                            'account_id' => $account->id,
                            'email' => $account->email,
                            'error' => $syncResult['error'] ?? 'Unknown error'
                        ];
                    }
                    
                } catch (\Exception $e) {
                    $this->logger->error('Polling account failed', [
                        'account_id' => $account->id,
                        'email' => $account->email,
                        'error' => $e->getMessage()
                    ]);
                    
                    $results['errors'][] = [
                        'account_id' => $account->id,
                        'email' => $account->email,
                        'error' => $e->getMessage()
                    ];
                }
            }
            
            $duration = microtime(true) - $startTime;
            
            $this->logger->info('Webcron polling job completed', [
                'accounts_processed' => $results['accounts_processed'],
                'emails_fetched' => $results['emails_fetched'],
                'duration_seconds' => round($duration, 2)
            ]);
            
            // Run auto-archiving job (after email polling)
            try {
                $archiveResult = $this->runAutoArchiving();
                $results['auto_archive'] = $archiveResult;
                
                $this->logger->info('Auto-archiving completed', $archiveResult);
            } catch (\Exception $archiveEx) {
                $this->logger->error('Auto-archiving failed', [
                    'error' => $archiveEx->getMessage()
                ]);
                $results['auto_archive'] = [
                    'error' => $archiveEx->getMessage()
                ];
            }
            
            // Housekeeping at most once per hour (each webcron call is a new
            // PHP process, so an in-process counter never triggered it)
            if ($this->dueHourly()) {
                try {
                    $results['attachments_purged'] = $this->attachmentStorage->purgeOrphans(
                        fn (array $ids): array => \Illuminate\Database\Capsule\Manager::table('emails')
                            ->whereIn('id', $ids)
                            ->pluck('id')
                            ->map(fn ($id) => (int) $id)
                            ->all()
                    );
                } catch (\Throwable $purgeEx) {
                    $this->logger->error('Attachment cleanup failed', ['error' => $purgeEx->getMessage()]);
                }

                try {
                    $integrityResult = $this->runIntegrityCheck();
                    $results['integrity_check'] = $integrityResult;
                    
                    if ($integrityResult['status'] !== 'ok') {
                        $this->logger->warning('Database integrity check found issues', $integrityResult);
                    }
                } catch (\Exception $integrityEx) {
                    $this->logger->error('Integrity check failed', [
                        'error' => $integrityEx->getMessage()
                    ]);
                    $results['integrity_check'] = [
                        'error' => $integrityEx->getMessage()
                    ];
                }
            }
            
            // Cache result
            self::$lastJobResult = $results;
            
            $this->releaseLock();
            
            return $results;
            
        } catch (\Throwable $e) {
            $this->releaseLock();
            
            $this->logger->error('Webcron polling job failed', [
                'error' => $e->getMessage()
            ]);
            
            throw $e;
        }
    }
    
    /**
     * {@inheritdoc}
     */
    public function pollAccount(int $accountId): array
    {
        $this->logger->info('Polling account', [
            'account_id' => $accountId
        ]);
        
        // Account validieren
        $account = $this->accountRepository->find($accountId);
        if (!$account) {
            throw WebcronException::accountNotFound($accountId);
        }
        
        if (!$account->is_active) {
            throw WebcronException::accountInactive($accountId);
        }
        
        try {
            $data = $this->syncService->syncAccount($accountId);
        } catch (\Throwable $e) {
            $this->logger->error('Account sync failed', [
                'account_id' => $accountId,
                'error' => $e->getMessage()
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }

        $this->logger->info('Account polled', [
            'account_id' => $accountId,
            'processed' => $data['processed'],
            'remaining' => $data['remaining'] ?? 0
        ]);

        return ['success' => true, 'data' => $data];
    }
    
    /**
     * {@inheritdoc}
     */
    public function getJobStatus(): array
    {
        return [
            'last_result' => self::$lastJobResult,
            'is_running' => $this->isLocked(),
            'timestamp' => date('c')
        ];
    }
    
    /**
     * {@inheritdoc}
     */
    public function testSetup(): array
    {
        $issues = [];
        
        // Check active accounts
        $accounts = $this->accountRepository->getActiveSharedAccounts();
        if (empty($accounts)) {
            $issues[] = 'No active IMAP accounts configured';
        }
        
        // Check API availability
        $healthUrl = rtrim($this->apiBaseUrl, '/') . '/api/system/health';
        $ch = curl_init($healthUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode !== 200) {
            $issues[] = "Internal API not reachable (HTTP {$httpCode})";
        }
        
        return [
            'status' => empty($issues) ? 'ok' : 'issues_found',
            'active_accounts' => count($accounts),
            'api_base_url' => $this->apiBaseUrl,
            'api_reachable' => $httpCode === 200,
            'issues' => $issues
        ];
    }
    
    /**
     * Run auto-archiving job (archives closed threads after X hours)
     * 
     * @return array Result with archived count
     */
    private function runAutoArchiving(): array
    {
        // TODO: Implement auto-archiving via SystemSettingsService
        //  For now, skip auto-archiving (not critical for email polling)
        return [
            'archived' => 0,
            'skipped' => true,
            'reason' => 'Auto-archiving not yet implemented'
        ];
    }
    
    /**
     * Run database integrity check
     * 
     * Checks for:
     * - Orphaned threads (message_count > 0 but no emails)
     * - Incorrect message_counts
     * - Emails with invalid thread_id
     * - Duplicate message_ids
     * - Empty threads
     * 
     * @return array Check results with issues found
     */
    private function runIntegrityCheck(): array
    {
        $this->logger->info('Running database integrity check');
        
        try {
            // Use Illuminate DB directly (no need for service layer here)
            $db = \Illuminate\Database\Capsule\Manager::table('threads');
            
            $issues = [];
            
            // Check 1: Orphaned threads (message_count > 0 but no emails)
            $orphanedCount = $db->from('threads as t')
                ->leftJoin('emails as e', 't.id', '=', 'e.thread_id')
                ->where('t.message_count', '>', 0)
                ->whereNull('e.id')
                ->groupBy('t.id')
                ->count();
            
            if ($orphanedCount > 0) {
                $issues[] = "Orphaned threads: {$orphanedCount}";
            }
            
            // Check 2: Threads with incorrect message_count
            $wrongCounts = \Illuminate\Database\Capsule\Manager::table('threads as t')
                ->leftJoin('emails as e', 't.id', '=', 'e.thread_id')
                ->selectRaw('COUNT(*) as count')
                ->groupBy('t.id', 't.message_count')
                ->havingRaw('t.message_count != COUNT(e.id)')
                ->count();
            
            if ($wrongCounts > 0) {
                $issues[] = "Wrong message_counts: {$wrongCounts}";
            }
            
            // Check 3: Emails with invalid thread_id
            $orphanedEmails = \Illuminate\Database\Capsule\Manager::table('emails as e')
                ->leftJoin('threads as t', 'e.thread_id', '=', 't.id')
                ->whereNull('t.id')
                ->count();
            
            if ($orphanedEmails > 0) {
                $issues[] = "Orphaned emails: {$orphanedEmails}";
            }
            
            // Check 4: Duplicate message_ids
            $duplicates = \Illuminate\Database\Capsule\Manager::table('emails')
                ->selectRaw('message_id, COUNT(*) as count')
                ->groupBy('message_id')
                ->having('count', '>', 1)
                ->count();
            
            if ($duplicates > 0) {
                $issues[] = "Duplicate message_ids: {$duplicates}";
            }
            
            $status = empty($issues) ? 'ok' : 'issues_found';
            
            if (!empty($issues)) {
                $this->logger->warning('Database integrity issues found', [
                    'issues' => $issues,
                    'recommendation' => 'Run: php scripts/maintenance/cleanup-orphaned-threads.php --archive'
                ]);
            } else {
                $this->logger->info('Database integrity check passed');
            }
            
            return [
                'status' => $status,
                'issues' => $issues,
                'checked_at' => date('Y-m-d H:i:s')
            ];
            
        } catch (\Exception $e) {
            $this->logger->error('Integrity check failed', [
                'error' => $e->getMessage()
            ]);
            
            return [
                'status' => 'error',
                'error' => $e->getMessage(),
                'checked_at' => date('Y-m-d H:i:s')
            ];
        }
    }
}
