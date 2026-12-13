<?php
/**
 * Cron Monitor Controller
 * 
 * Handles cron monitoring endpoints (admin only)
 */

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use CiInbox\App\Services\CronMonitorService;
use CiInbox\Modules\Logger\LoggerInterface;

class CronMonitorController extends Controller
{
    public function __construct(
        private CronMonitorService $service,
        private LoggerInterface $logger
    ) {}
    
    /**
     * GET /api/admin/cron/status
     * Get current cron service status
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
            $this->logger->error('[CronMonitorController] Failed to get status', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/cron/history
     * Get execution history
     */
    public function getHistory(Request $request, Response $response): Response
    {
        try {
            $params = $request->getQueryParams();
            $limit = isset($params['limit']) ? (int)$params['limit'] : 20;
            
            $history = $this->service->getHistory($limit);
            
            return $this->json($response, [
                'success' => true,
                'data' => $history
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[CronMonitorController] Failed to get history', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/cron/statistics
     * Get cron execution statistics
     */
    public function getStatistics(Request $request, Response $response): Response
    {
        try {
            $stats = $this->service->getStatistics();
            
            return $this->json($response, [
                'success' => true,
                'data' => $stats
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[CronMonitorController] Failed to get statistics', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/cron/webhook
     * Get webhook configuration (URL and token)
     */
    public function getWebhook(Request $request, Response $response): Response
    {
        try {
            $config = $this->service->getWebhookConfig();
            
            return $this->json($response, [
                'success' => true,
                'data' => $config
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[CronMonitorController] Failed to get webhook config', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/cron/webhook/regenerate
     * Regenerate webhook token
     */
    public function regenerateWebhook(Request $request, Response $response): Response
    {
        try {
            $result = $this->service->regenerateWebhookToken();
            
            return $this->json($response, [
                'success' => $result['success'],
                'data' => [
                    'token' => $result['token'],
                    'url' => $result['url']
                ],
                'message' => $result['message']
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('[CronMonitorController] Failed to regenerate webhook', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
