<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Models\CronExecution;
use CiInbox\App\Models\Email;
use CiInbox\App\Models\ImapAccount;
use CiInbox\Modules\Logger\LoggerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Small status endpoints used by the admin cron and logger pages
 * (/api/system/*). Admin only.
 */
class SystemStatusController extends Controller
{
    private const PROJECT_ROOT = __DIR__ . '/../../..';

    public function __construct(private LoggerInterface $logger) {}

    /** GET /api/system/health */
    public function health(Request $request, Response $response): Response
    {
        try {
            $diskFree = disk_free_space(self::PROJECT_ROOT);
            $diskTotal = disk_total_space(self::PROJECT_ROOT);

            return $this->success($response, [
                'database' => 'OK',
                'disk_space_free_gb' => round($diskFree / 1024 / 1024 / 1024, 2),
                'disk_space_total_gb' => round($diskTotal / 1024 / 1024 / 1024, 2),
                'disk_space_used_percent' => round((1 - $diskFree / $diskTotal) * 100, 1),
                'php_version' => PHP_VERSION,
                'imap_accounts' => ImapAccount::where('is_active', true)->count(),
                'timestamp' => time(),
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Health check failed', ['error' => $e->getMessage()]);
            return $this->error($response, 'Health check failed', 500);
        }
    }

    /** GET /api/system/cron-status */
    public function cronStatus(Request $request, Response $response): Response
    {
        try {
            $latest = CronExecution::orderBy('execution_timestamp', 'desc')->first();

            $now = new \DateTime();
            $last24h = CronExecution::where('execution_timestamp', '>=', (new \DateTime())->modify('-24 hours'))->get();
            $total = $last24h->count();
            $successRate = $total > 0
                ? round(($last24h->where('status', 'success')->count() / $total) * 100, 1)
                : 0;

            return $this->success($response, [
                'last_poll_at' => $latest ? $latest->execution_timestamp->format('Y-m-d H:i:s') : null,
                'minutes_ago' => $latest ? (int) abs($latest->execution_timestamp->diffInMinutes($now)) : null,
                'status' => $latest ? $latest->status : 'never_run',
                'interval' => 15, // default interval
                'success_rate' => $successRate,
                'emails_today' => Email::whereDate('created_at', $now->format('Y-m-d'))->count(),
                'executions_24h' => $total,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Cron status check failed', ['error' => $e->getMessage()]);
            return $this->error($response, 'Cron status unavailable', 500);
        }
    }

    /** GET /api/system/errors?limit=20 - latest errors and warnings from today's log */
    public function errors(Request $request, Response $response): Response
    {
        try {
            $limit = max(1, (int) ($request->getQueryParams()['limit'] ?? 20));
            $errors = [];

            $logFiles = glob(self::PROJECT_ROOT . '/logs/app-*.log') ?: [];
            rsort($logFiles); // newest date first
            if ($logFiles !== []) {
                $lines = file($logFiles[0], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                foreach (array_reverse($lines) as $line) {
                    if (count($errors) >= $limit) {
                        break;
                    }
                    $entry = json_decode($line, true);
                    $level = strtolower((string) ($entry['level'] ?? ''));
                    if (!in_array($level, ['error', 'warning', 'critical', 'alert', 'emergency'], true)) {
                        continue;
                    }
                    $errors[] = [
                        'time' => $entry['timestamp'] ?? '—',
                        'level' => $level,
                        'message' => $entry['message'] ?? 'Unknown error',
                        'context' => $entry['context'] ?? [],
                    ];
                }
            }

            return $this->success($response, ['errors' => $errors, 'total' => count($errors)]);
        } catch (\Exception $e) {
            $this->logger->error('Error log fetch failed', ['error' => $e->getMessage()]);
            return $this->error($response, 'Failed to fetch error log', 500);
        }
    }
}
