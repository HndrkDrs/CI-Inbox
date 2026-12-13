<?php
declare(strict_types=1);

/**
 * Webcron Routes
 *
 * Endpoints for e-mail polling via an external cron service (cron-job.org,
 * the hoster's cron panel, ...). All endpoints require the webcron token that
 * the admin sees under Admin > Cron. Token via ?token=..., header
 * X-Webhook-Token or "Authorization: Bearer ...".
 *
 * Optional IP allow-list: WEBCRON_ALLOWED_IPS=1.2.3.4,5.6.7.8 in .env.
 */

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use CiInbox\Modules\Webcron\WebcronManagerInterface;
use CiInbox\Modules\Logger\LoggerInterface;
use CiInbox\App\Controllers\WebhookController;
use CiInbox\App\Services\CronMonitorService;

return function (RouteCollectorProxy $group) {

    $json = function (Response $response, array $data, int $status = 200): Response {
        $response->getBody()->write(json_encode($data));
        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    };

    /**
     * Returns an error response if the request is not allowed, else null.
     */
    $deny = function (Request $request, Response $response) use ($json): ?Response {
        $container = \CiInbox\Core\Container::getInstance();
        $logger = $container->get(LoggerInterface::class);
        $config = $container->get('webcron.config');
        $clientIp = \CiInbox\Core\ClientIp::from($request->getServerParams());

        // Entries may be single IPs or CIDR ranges
        $allowed = array_values(array_filter($config['allowed_ips'] ?? []));
        if ($allowed && !\CiInbox\Core\ClientIp::matchesAny($clientIp, $allowed)) {
            $logger->warning('Webcron: IP not allowed', ['ip' => $clientIp]);
            return $json($response, ['success' => false, 'error' => 'IP not allowed'], 403);
        }

        $token = $container->get(WebhookController::class)->getAuthToken($request);
        if (!$container->get(CronMonitorService::class)->isValidWebhookToken($token)) {
            $logger->warning('Webcron: invalid token', ['ip' => $clientIp]);
            return $json($response, ['success' => false, 'error' => 'Invalid token'], 401);
        }
        return null;
    };

    /**
     * GET|POST /webcron/poll - fetch new mail for all active accounts.
     * Logged in the cron monitor.
     */
    $group->map(['GET', 'POST'], '/poll', function (Request $request, Response $response) use ($deny) {
        if ($denied = $deny($request, $response)) {
            return $denied;
        }
        $controller = \CiInbox\Core\Container::getInstance()->get(WebhookController::class);
        return $controller->pollEmails($request, $response);
    });

    /**
     * GET /webcron/status - job status for monitoring.
     */
    $group->get('/status', function (Request $request, Response $response) use ($deny, $json) {
        if ($denied = $deny($request, $response)) {
            return $denied;
        }
        try {
            $status = \CiInbox\Core\Container::getInstance()->get(WebcronManagerInterface::class)->getJobStatus();
            return $json($response, ['success' => true, 'status' => $status]);
        } catch (\Exception $e) {
            return $json($response, ['success' => false, 'error' => 'Status unavailable'], 500);
        }
    });

    /**
     * GET /webcron/test - checks the setup without fetching mail.
     */
    $group->get('/test', function (Request $request, Response $response) use ($deny, $json) {
        if ($denied = $deny($request, $response)) {
            return $denied;
        }
        try {
            $result = \CiInbox\Core\Container::getInstance()->get(WebcronManagerInterface::class)->testSetup();
            return $json($response, $result);
        } catch (\Exception $e) {
            return $json($response, ['success' => false, 'error' => 'Test failed'], 500);
        }
    });
};
