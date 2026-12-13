<?php
/**
 * Database Admin Controller
 * 
 * Handles database administration endpoints for admin interface.
 */

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use CiInbox\App\Services\DatabaseAdminService;
use CiInbox\Modules\Logger\LoggerInterface;

class DatabaseAdminController extends Controller
{
    public function __construct(
        private DatabaseAdminService $service,
        private LoggerInterface $logger
    ) {}
    
    /**
     * GET /api/admin/database/status
     * Get database connection status and statistics
     */
    public function getStatus(Request $request, Response $response): Response
    {
        try {
            $status = $this->service->getStatus();
            
            return $this->json($response, [
                'success' => true,
                'data' => $status
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[DatabaseAdminController] getStatus failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/database/tables
     * List all tables with sizes and row counts
     */
    public function getTables(Request $request, Response $response): Response
    {
        try {
            $tables = $this->service->getTables();
            
            return $this->json($response, [
                'success' => true,
                'data' => $tables
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[DatabaseAdminController] getTables failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/database/optimize
     * Optimize all database tables
     */
    public function optimize(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->optimizeTables();
            
            return $this->json($response, [
                'success' => $result['success'],
                'data' => $result,
                'message' => $result['message']
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[DatabaseAdminController] optimize failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/database/analyze
     * Analyze all database tables
     */
    public function analyze(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->analyzeTables();
            
            return $this->json($response, [
                'success' => $result['success'],
                'data' => $result,
                'message' => $result['message']
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[DatabaseAdminController] analyze failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/database/orphaned
     * Check for orphaned data in database
     */
    public function checkOrphaned(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->checkOrphanedData();
            
            return $this->json($response, [
                'success' => true,
                'data' => $result
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[DatabaseAdminController] checkOrphaned failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/database/migrations
     * Get migration status
     */
    public function getMigrations(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->getMigrationStatus();
            
            return $this->json($response, [
                'success' => true,
                'data' => $result
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[DatabaseAdminController] getMigrations failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * POST /api/admin/database/migrations/run
     * Run pending migrations (database update after uploading a new version)
     */
    public function runMigrations(Request $request, Response $response): Response
    {
        try {
            $ran = $this->service->runMigrations();

            return $this->json($response, [
                'success' => true,
                'data' => ['ran' => $ran],
                'message' => $ran === []
                    ? 'Database is already up to date'
                    : count($ran) . ' migration(s) applied',
            ]);
        } catch (\Throwable $e) {
            return $this->json($response, [
                'success' => false,
                'error' => 'Migration failed: ' . $e->getMessage(),
            ], 500);
        }
    }
}
