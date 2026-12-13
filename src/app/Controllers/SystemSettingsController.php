<?php

namespace CiInbox\App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use CiInbox\App\Services\SystemSettingsService;
use CiInbox\App\Services\AutoDiscoverService;
use CiInbox\Modules\Logger\LoggerInterface;

/**
 * SystemSettings Controller
 * 
 * Handles system-wide configuration endpoints (admin only).
 */
class SystemSettingsController extends Controller
{
    public function __construct(
        private SystemSettingsService $service,
        private AutoDiscoverService $autoDiscover,
        private LoggerInterface $logger
    ) {}
    
    /**
     * GET /api/admin/settings/imap
     * Get IMAP configuration
     */
    public function getImapConfig(Request $request, Response $response): Response
    {
        try {
            $config = $this->service->getImapConfig();
            
            return $this->json($response, [
                'success' => true,
                'data' => $config
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to get IMAP config', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * PUT /api/admin/settings/imap
     * Update IMAP configuration
     */
    public function updateImapConfig(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            
            $userId = $request->getAttribute('user_id') ?? ($_SESSION['user_id'] ?? null);
            $config = $this->service->updateImapConfig((array) $data, $userId !== null ? (int) $userId : null);
            
            return $this->json($response, [
                'success' => true,
                'data' => $config,
                'message' => 'IMAP configuration updated successfully'
            ]);
            
        } catch (\InvalidArgumentException $e) {
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 400);
        } catch (\Exception $e) {
            $this->logger->error('Failed to update IMAP config', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/settings/imap/test
     * Test IMAP connection
     */
    public function testImapConnection(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            
            // Test with provided config or use stored config
            $result = $this->service->testImapConnection($data ?? null);
            
            return $this->json($response, [
                'success' => $result['success'],
                'message' => $result['message'],
                'data' => $result['folders'] ?? []
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to test IMAP connection', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/settings/smtp
     * Get SMTP configuration
     */
    public function getSmtpConfig(Request $request, Response $response): Response
    {
        try {
            $config = $this->service->getSmtpConfig();
            
            // Mask password in response
            if (!empty($config['password'])) {
                $config['password'] = '********';
            }
            
            return $this->json($response, [
                'success' => true,
                'data' => $config
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to get SMTP config', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * PUT /api/admin/settings/smtp
     * Update SMTP configuration
     */
    public function updateSmtpConfig(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            
            $config = $this->service->updateSmtpConfig($data);
            
            // Mask password in response
            if (!empty($config['password'])) {
                $config['password'] = '********';
            }
            
            return $this->json($response, [
                'success' => true,
                'data' => $config,
                'message' => 'SMTP configuration updated successfully'
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to update SMTP config', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/settings/smtp/test
     * Test SMTP connection
     */
    public function testSmtpConnection(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            
            $testEmail = $data['test_email'] ?? null;
            unset($data['test_email']);
            
            // Test with provided config or use stored config
            $result = $this->service->testSmtpConnection(
                empty($data) ? null : $data,
                $testEmail
            );
            
            return $this->json($response, [
                'success' => $result['success'],
                'message' => $result['message']
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to test SMTP connection', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * GET /api/admin/settings
     * Get all settings (admin view)
     */
    public function getAllSettings(Request $request, Response $response): Response
    {
        try {
            $settings = $this->service->getAllSettings();
            
            return $this->json($response, [
                'success' => true,
                'data' => $settings
            ]);
            
        } catch (\Exception $e) {
            $this->logger->error('Failed to get all settings', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/settings/imap/autodiscover
     * Auto-discover IMAP configuration from email address
     */
    public function autodiscoverImap(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            $email = $data['email'] ?? null;
            
            if (empty($email)) {
                throw new \InvalidArgumentException('Email address is required');
            }
            
            $result = $this->autoDiscover->discoverImap($email);
            
            return $this->json($response, $result);
            
        } catch (\Exception $e) {
            $this->logger->error('IMAP autodiscover failed', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * POST /api/admin/settings/smtp/autodiscover
     * Auto-discover SMTP configuration from email address
     */
    public function autodiscoverSmtp(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            $email = $data['email'] ?? null;
            
            if (empty($email)) {
                throw new \InvalidArgumentException('Email address is required');
            }
            
            $result = $this->autoDiscover->discoverSmtp($email);
            
            return $this->json($response, $result);
            
        } catch (\Exception $e) {
            $this->logger->error('SMTP autodiscover failed', [
                'exception' => $e->getMessage()
            ]);
            
            return $this->json($response, [
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
