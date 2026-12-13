<?php

declare(strict_types=1);

namespace CiInbox\App\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use CiInbox\Core\ClientIp;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Response as SlimResponse;

/**
 * Rate Limiting Middleware
 * 
 * Implements rate limiting to prevent abuse and DDoS attacks.
 * File based (data/cache/ratelimit), works on shared hosting.
 */
class RateLimitMiddleware implements MiddlewareInterface
{
    private LoggerInterface $logger;
    private int $maxRequests;
    private int $windowSeconds;
    private string $storagePath;
    
    /**
     * @param LoggerInterface $logger
     * @param int $maxRequests Maximum requests per window (default: 100)
     * @param int $windowSeconds Time window in seconds (default: 60)
     * @param string|null $storagePath Path for rate limit data storage
     */
    public function __construct(
        LoggerInterface $logger,
        int $maxRequests = 100,
        int $windowSeconds = 60,
        ?string $storagePath = null
    ) {
        $this->logger = $logger;
        $this->maxRequests = $maxRequests;
        $this->windowSeconds = $windowSeconds;
        $this->storagePath = $storagePath ?? dirname(__DIR__, 3) . '/data/cache/ratelimit';

        if (!is_dir($this->storagePath) && !@mkdir($this->storagePath, 0775, true) && !is_dir($this->storagePath)) {
            // Fall back to the system temp dir rather than failing requests
            $this->storagePath = sys_get_temp_dir() . '/ci-inbox-rate-limits';
            @mkdir($this->storagePath, 0775, true);
        }
    }
    
    /**
     * Process the request through the middleware
     */
    public function process(Request $request, RequestHandlerInterface $handler): Response
    {
        $clientId = $this->getClientIdentifier($request);
        $rateLimitKey = $this->getRateLimitKey($clientId);
        
        // Get current request count
        $requestData = $this->getRequestData($rateLimitKey);
        $currentTime = time();
        
        // Check if we're in a new window
        if ($requestData['window_start'] < $currentTime - $this->windowSeconds) {
            // Reset for new window
            $requestData = [
                'window_start' => $currentTime,
                'request_count' => 0
            ];
        }
        
        // Increment request count
        $requestData['request_count']++;
        
        // Save updated data
        $this->saveRequestData($rateLimitKey, $requestData);
        
        // Check if rate limit exceeded
        if ($requestData['request_count'] > $this->maxRequests) {
            $this->logger->warning('Rate limit exceeded', [
                'client_id' => $clientId,
                'request_count' => $requestData['request_count'],
                'max_requests' => $this->maxRequests,
                'path' => $request->getUri()->getPath()
            ]);
            
            return $this->rateLimitExceededResponse($requestData);
        }
        
        // Add rate limit headers to response
        $response = $handler->handle($request);
        
        return $response
            ->withHeader('X-RateLimit-Limit', (string) $this->maxRequests)
            ->withHeader('X-RateLimit-Remaining', (string) max(0, $this->maxRequests - $requestData['request_count']))
            ->withHeader('X-RateLimit-Reset', (string) ($requestData['window_start'] + $this->windowSeconds));
    }
    
    /**
     * Get client identifier (IP address with optional session)
     */
    private function getClientIdentifier(Request $request): string
    {
        // X-Forwarded-For only counts behind a configured TRUSTED_PROXIES entry
        $ip = ClientIp::from($request->getServerParams());

        // Signed-in users get their own budget (a team behind one office IP
        // must not share 100 requests/minute); anonymous requests count per IP.
        // This middleware runs before AuthMiddleware, so open the session here.
        if (session_status() !== PHP_SESSION_ACTIVE && function_exists('ci_session_start') && !headers_sent()) {
            \ci_session_start();
        }
        $userId = $_SESSION['user_id'] ?? null;

        // Hash for privacy - use delimiter to prevent collisions
        return hash('sha256', $userId !== null ? 'user|' . $userId : 'ip|' . $ip);
    }
    
    /**
     * Get rate limit key for storage
     */
    private function getRateLimitKey(string $clientId): string
    {
        return $this->storagePath . '/rate_' . substr($clientId, 0, 16);
    }
    
    /**
     * Get request data from storage
     */
    private function getRequestData(string $key): array
    {
        if (file_exists($key)) {
            $data = @file_get_contents($key);
            if ($data !== false) {
                $decoded = json_decode($data, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
        
        return [
            'window_start' => time(),
            'request_count' => 0
        ];
    }
    
    /**
     * Save request data to storage
     */
    private function saveRequestData(string $key, array $data): void
    {
        @file_put_contents($key, json_encode($data), LOCK_EX);
    }
    
    /**
     * Generate rate limit exceeded response
     */
    private function rateLimitExceededResponse(array $requestData): Response
    {
        $response = new SlimResponse();
        $retryAfter = ($requestData['window_start'] + $this->windowSeconds) - time();
        
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => 'Too Many Requests',
            'message' => 'Rate limit exceeded. Please try again later.',
            'retry_after' => max(1, $retryAfter)
        ]));
        
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Retry-After', (string) max(1, $retryAfter))
            ->withHeader('X-RateLimit-Limit', (string) $this->maxRequests)
            ->withHeader('X-RateLimit-Remaining', '0')
            ->withHeader('X-RateLimit-Reset', (string) ($requestData['window_start'] + $this->windowSeconds))
            ->withStatus(429);
    }
    
    /**
     * Clean up old rate limit files (should be called periodically)
     */
    public function cleanup(): int
    {
        $deleted = 0;
        $cutoff = time() - ($this->windowSeconds * 2);
        
        foreach (glob($this->storagePath . '/rate_*') as $file) {
            if (filemtime($file) < $cutoff) {
                @unlink($file);
                $deleted++;
            }
        }
        
        return $deleted;
    }
}
