<?php
declare(strict_types=1);

namespace CiInbox\App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use CiInbox\App\Services\ImapSyncService;
use Psr\Log\LoggerInterface;

/**
 * IMAP Controller
 * 
 * Dünner Controller für IMAP-API-Endpoints.
 * Delegiert Business Logic an ImapSyncService.
 */
class ImapController
{
    public function __construct(
        private ImapSyncService $imapSyncService,
        private LoggerInterface $logger
    ) {}
    
    /**
     * Synchronize IMAP account - fetch new emails
     * 
     * POST /api/imap/accounts/{id}/sync
     *
     * @param Request $request
     * @param Response $response
     * @param array $args ['id' => account_id]
     * @return Response
     */
    public function syncAccount(Request $request, Response $response, array $args): Response
    {
        $accountId = (int) $args['id'];
        
        try {
            $result = $this->imapSyncService->syncAccount($accountId);
            
            return $this->jsonResponse($response, [
                'success' => true,
                'data' => $result
            ]);
        } catch (\RuntimeException $e) {
            $statusCode = $e->getCode() ?: 400;
            
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], $statusCode);
        } catch (\Exception $e) {
            $this->logger->error('API: IMAP sync failed', [
                'account_id' => $accountId,
                'error' => $e->getMessage()
            ]);
            
            return $this->jsonResponse($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Helper: JSON response
     */
    private function jsonResponse(Response $response, array $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
