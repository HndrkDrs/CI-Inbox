<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\BackupService;
use CiInbox\Modules\Logger\LoggerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Admin backup API (/api/admin/backup/*). Admin only.
 */
class BackupController extends Controller
{
    public function __construct(
        private BackupService $backupService,
        private LoggerInterface $logger
    ) {}

    /** POST /api/admin/backup/create */
    public function create(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Backup creation failed',
            fn () => $this->success($response, $this->backupService->createBackup()));
    }

    /** GET /api/admin/backup/list */
    public function list(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Backup list failed',
            fn () => $this->success($response, $this->backupService->listBackups()));
    }

    /** GET /api/admin/backup/download/{filename} */
    public function download(Request $request, Response $response, array $args): Response
    {
        return $this->guard($response, 'Backup download failed', function () use ($response, $args) {
            $filename = (string) $args['filename'];
            $path = $this->backupService->getBackupPath($filename); // validates the name
            if ($path === null) {
                return $this->error($response, 'Backup not found', 404);
            }

            $response->getBody()->write((string) file_get_contents($path));
            return $response
                ->withHeader('Content-Type', 'application/gzip')
                ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
                ->withHeader('Content-Length', (string) filesize($path));
        });
    }

    /** DELETE /api/admin/backup/delete/{filename} */
    public function delete(Request $request, Response $response, array $args): Response
    {
        return $this->guard($response, 'Backup deletion failed', function () use ($response, $args) {
            if ($this->backupService->deleteBackup((string) $args['filename'])) {
                return $this->json($response, ['success' => true]);
            }
            return $this->error($response, 'Backup not found or deletion failed', 200);
        });
    }

    /** POST /api/admin/backup/cleanup {retention_days} */
    public function cleanup(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Backup cleanup failed', function () use ($request, $response) {
            $retentionDays = (int) ($this->body($request)['retention_days'] ?? 30);
            $deleted = $this->backupService->cleanupOldBackups($retentionDays);
            return $this->success($response, ['deleted_count' => $deleted]);
        });
    }

    /** GET /api/admin/backup/schedule */
    public function getSchedule(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Get schedule failed',
            fn () => $this->success($response, $this->backupService->getSchedule()));
    }

    /** PUT /api/admin/backup/schedule */
    public function updateSchedule(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Update schedule failed', fn () => $this->success(
            $response,
            $this->backupService->updateSchedule($this->body($request)),
            200,
            ['message' => 'Schedule updated successfully']
        ));
    }

    /** GET /api/admin/backup/usage */
    public function usage(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Get storage usage failed',
            fn () => $this->success($response, $this->backupService->getStorageUsage()));
    }

    /** GET /api/admin/backup/storage */
    public function getStorage(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Get external storage failed',
            fn () => $this->success($response, $this->backupService->getExternalStorage()));
    }

    /** PUT /api/admin/backup/storage */
    public function updateStorage(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Update external storage failed', fn () => $this->success(
            $response,
            $this->backupService->updateExternalStorage($this->body($request)),
            200,
            ['message' => 'External storage configuration updated']
        ), 400);
    }

    /** POST /api/admin/backup/storage/test */
    public function testStorage(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Test external storage failed', function () use ($request, $response) {
            $result = $this->backupService->testExternalStorage($this->body($request));
            return $this->json($response, $result, !empty($result['success']) ? 200 : 400);
        });
    }

    /** DELETE /api/admin/backup/storage */
    public function deleteStorage(Request $request, Response $response): Response
    {
        return $this->guard($response, 'Delete external storage failed', function () use ($response) {
            $success = $this->backupService->deleteExternalStorage();
            return $this->json($response, [
                'success' => $success,
                'message' => $success ? 'External storage configuration removed' : 'Failed to remove configuration',
            ]);
        });
    }

    /**
     * Run $action; on failure log and answer {"success":false,"error":...}.
     */
    private function guard(Response $response, string $logMessage, callable $action, int $errorStatus = 500): Response
    {
        try {
            return $action();
        } catch (\Exception $e) {
            $this->logger->error($logMessage, ['error' => $e->getMessage()]);
            return $this->error($response, $e->getMessage(), $errorStatus);
        }
    }
}
