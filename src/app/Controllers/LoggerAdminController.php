<?php
/**
 * Logger Admin Controller
 * 
 * Handles logger configuration and viewing endpoints for admin interface.
 */

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use CiInbox\App\Services\LoggerAdminService;
use CiInbox\Modules\Logger\LoggerInterface;

class LoggerAdminController extends Controller
{
    public function __construct(
        private LoggerAdminService $service,
        private LoggerInterface $logger
    ) {}
    
    /**
     * GET /api/admin/logger/level
     * Get current log level configuration
     */
    public function getLevel(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->getLogLevel();
            
            return $this->json($response, [
                'success' => true,
                'data' => $result
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[LoggerAdminController] getLevel failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * PUT /api/admin/logger/level
     * Set log level
     */
    public function setLevel(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            $level = $data['level'] ?? null;
            
            if (!$level) {
                return $this->json($response, [
                    'success' => false,
                    'error' => 'Log level is required'
                ], 400);
            }
            
            $result = $this->service->setLogLevel($level);
            
            return $this->json($response, [
                'success' => $result['success'],
                'data' => $result,
                'message' => $result['message']
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[LoggerAdminController] setLevel failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/logger/stream
     * Get log entries (for live viewer)
     */
    public function getStream(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $limit = isset($params['limit']) ? (int)$params['limit'] : 100;
            $level = $params['level'] ?? null;
            $search = $params['search'] ?? null;
            
            if ($level === 'all') {
                $level = null;
            }
            
            $result = $this->service->getLogEntries($limit, $level, $search);
            
            return $this->json($response, [
                'success' => true,
                'data' => $result
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[LoggerAdminController] getStream failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/logger/stats
     * Get log file statistics
     */
    public function getStats(Request $request, Response $response): Response
    {
        try {
            $stats = $this->service->getLogStats();
            
            return $this->json($response, [
                'success' => true,
                'data' => $stats
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[LoggerAdminController] getStats failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/logger/clear
     * Clear all log files
     */
    public function clearLogs(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->clearLogs();
            
            return $this->json($response, [
                'success' => $result['success'],
                'data' => $result,
                'message' => $result['message']
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[LoggerAdminController] clearLogs failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/logger/download
     * Download logs as a single file
     */
    public function downloadLogs(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->downloadLogs();
            
            if (!$result['success']) {
                return $this->json($response, [
                    'success' => false,
                    'error' => $result['message'] ?? 'Failed to download logs'
                ], 404);
            }
            
            $response->getBody()->write($result['content']);
            
            return $response
                ->withHeader('Content-Type', 'text/plain')
                ->withHeader('Content-Disposition', 'attachment; filename="' . $result['filename'] . '"');
            
        } catch (\Exception $e) {
            $this->logger->error('[LoggerAdminController] downloadLogs failed', [
                'error' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
