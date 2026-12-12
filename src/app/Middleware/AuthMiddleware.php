<?php

declare(strict_types=1);

namespace CiInbox\App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Response as SlimResponse;

/**
 * Authentication Middleware
 * 
 * PSR-15 compliant middleware for session-based authentication.
 * Validates user session and sets user attributes on request.
 */
class AuthMiddleware implements MiddlewareInterface
{
    private LoggerInterface $logger;
    
    /**
     * Session timeout in seconds (default: 8 hours)
     */
    private int $sessionTimeout;
    
    public function __construct(LoggerInterface $logger, int $sessionTimeout = 28800)
    {
        $this->logger = $logger;
        $this->sessionTimeout = $sessionTimeout;
    }
    
    /**
     * Process the request through the middleware
     */
    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        // Start session if not already started
        if (session_status() === PHP_SESSION_NONE) {
            \ci_session_start();
        }
        
        // Check if user is authenticated
        if (!$this->isAuthenticated()) {
            return $this->unauthorizedResponse();
        }
        
        // Check session timeout
        if ($this->isSessionExpired()) {
            $this->logger->info('Session expired due to inactivity', [
                'user_id' => $_SESSION['user_id'] ?? null,
                'last_activity' => $_SESSION['last_activity'] ?? null
            ]);
            session_unset();
            session_destroy();
            return $this->unauthorizedResponse('Session expired');
        }
        
        // Update last activity timestamp
        $_SESSION['last_activity'] = time();
        
        // Get user data from session
        $userId = (int) ($_SESSION['user_id'] ?? 0);
        $userEmail = $_SESSION['user_email'] ?? null;
        $userRole = $_SESSION['user_role'] ?? 'user';
        
        if ($userId === 0 || $userEmail === null) {
            $this->logger->warning('Invalid session data', [
                'session_id' => session_id(),
                'has_user_id' => isset($_SESSION['user_id']),
                'has_user_email' => isset($_SESSION['user_email'])
            ]);
            return $this->unauthorizedResponse();
        }
        
        // Re-check the account on every request: a deactivated user or a
        // demoted admin must lose access immediately, not at session expiry.
        try {
            $user = \CiInbox\App\Models\User::find($userId);
        } catch (\Throwable $e) {
            $this->logger->error('Auth: user lookup failed', ['error' => $e->getMessage()]);
            return $this->unauthorizedResponse();
        }
        if (!$user || !$user->is_active) {
            $this->logger->warning('Auth: session of missing or deactivated user rejected', [
                'user_id' => $userId
            ]);
            session_unset();
            session_destroy();
            return $this->unauthorizedResponse();
        }
        $userRole = (string) ($user->role ?? 'user');
        $_SESSION['user_role'] = $userRole;

        // Add user attributes to request
        $request = $request
            ->withAttribute('user_id', $userId)
            ->withAttribute('user_email', $userEmail)
            ->withAttribute('user_role', $userRole)
            ->withAttribute('user', [
                'id' => $userId,
                'email' => $userEmail,
                'role' => $userRole
            ]);
        
        $this->logger->debug('User authenticated', [
            'user_id' => $userId,
            'user_email' => $userEmail,
            'path' => $request->getUri()->getPath()
        ]);
        
        // Continue to next middleware/handler
        return $handler->handle($request);
    }
    
    /**
     * Check if the current session is authenticated
     */
    private function isAuthenticated(): bool
    {
        return isset($_SESSION['user_id']) && 
               isset($_SESSION['user_email']) && 
               !empty($_SESSION['user_id']);
    }
    
    /**
     * Check if the session has expired due to inactivity
     */
    private function isSessionExpired(): bool
    {
        if (!isset($_SESSION['last_activity'])) {
            // First request after login - set initial timestamp
            $_SESSION['last_activity'] = time();
            return false;
        }
        
        return (time() - $_SESSION['last_activity']) > $this->sessionTimeout;
    }
    
    /**
     * Generate unauthorized response
     */
    private function unauthorizedResponse(string $message = 'Authentication required'): Response
    {
        $response = new SlimResponse();
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => 'Unauthorized',
            'message' => $message
        ]));
        
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus(401);
    }
}
