<?php

declare(strict_types=1);

namespace CiInbox\App\Controllers;

use CiInbox\App\Services\WebPushService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Web Push subscriptions for the PWA (/api/push/*).
 */
class PushController extends Controller
{
    public function __construct(private WebPushService $push) {}

    /** GET /api/push/public-key - VAPID key for PushManager.subscribe() */
    public function publicKey(Request $request, Response $response): Response
    {
        return $this->json($response, ['success' => true, 'public_key' => $this->push->getPublicKey()]);
    }

    /** POST /api/push/subscribe {endpoint, keys: {p256dh, auth}} - this device */
    public function subscribe(Request $request, Response $response): Response
    {
        $data = $this->body($request);
        $endpoint = (string) ($data['endpoint'] ?? '');
        $p256dh = (string) ($data['keys']['p256dh'] ?? '');
        $auth = (string) ($data['keys']['auth'] ?? '');
        if ($endpoint === '' || $p256dh === '' || $auth === '') {
            return $this->error($response, 'endpoint and keys required');
        }

        try {
            $this->push->subscribe(
                (int) $this->userId($request),
                $endpoint,
                $p256dh,
                $auth,
                $request->getHeaderLine('User-Agent') ?: null
            );
            return $this->json($response, ['success' => true], 201);
        } catch (\InvalidArgumentException $e) {
            return $this->error($response, $e->getMessage());
        }
    }

    /** POST /api/push/unsubscribe {endpoint} */
    public function unsubscribe(Request $request, Response $response): Response
    {
        $removed = $this->push->unsubscribe(
            (int) $this->userId($request),
            (string) ($this->body($request)['endpoint'] ?? '')
        );
        return $this->json($response, ['success' => true, 'removed' => $removed]);
    }

    /** POST /api/push/test - test notification to all of my devices */
    public function test(Request $request, Response $response): Response
    {
        $this->push->queue([(int) $this->userId($request)], [
            'title' => 'CI-Inbox',
            'body' => function_exists('__') ? __('push.test_body') : 'Benachrichtigungen funktionieren.',
            'url' => '/inbox.php',
            'tag' => 'test',
        ]);
        $sent = $this->push->flush();
        return $this->json($response, ['success' => $sent > 0, 'sent' => $sent]);
    }
}
