<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\PushSubscription;
use CiInbox\App\Repositories\SystemSettingRepositoryInterface;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Psr\Log\LoggerInterface;

/**
 * Web Push transport (VAPID, minishlink/web-push ^11 + Guzzle as PSR-18 client)
 * and subscription management.
 *
 * - VAPID keys are generated on first use and stored in system_settings
 *   (private key encrypted). No server config needed: works on shared hosting.
 * - Messages are queued and sent in one batch on flush() (end of request).
 * - Expired subscriptions (404/410 from the push service) are deleted.
 */
class WebPushService implements PushSenderInterface
{
    private const KEY_PUBLIC = 'push.vapid_public_key';
    private const KEY_PRIVATE = 'push.vapid_private_key';

    /** @var array<int, array{userIds: int[], payload: array}> */
    private array $queue = [];
    private bool $shutdownRegistered = false;

    public function __construct(
        private SystemSettingRepositoryInterface $settings,
        private LoggerInterface $logger,
        private string $subject
    ) {}

    /**
     * Public VAPID key for the browser (applicationServerKey).
     */
    public function getPublicKey(): string
    {
        return $this->getVapidKeys()['publicKey'];
    }

    public function subscribe(int $userId, string $endpoint, string $publicKey, string $authToken, ?string $userAgent = null): PushSubscription
    {
        if (!str_starts_with($endpoint, 'https://')) {
            throw new \InvalidArgumentException('Push endpoint must be https');
        }

        $subscription = PushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $endpoint)],
            [
                'user_id' => $userId,
                'endpoint' => $endpoint,
                'public_key' => $publicKey,
                'auth_token' => $authToken,
                'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 255) : null,
            ]
        );

        $this->logger->info('Push subscription saved', ['user_id' => $userId, 'subscription_id' => $subscription->id]);
        return $subscription;
    }

    public function unsubscribe(int $userId, string $endpoint): bool
    {
        $deleted = PushSubscription::where('endpoint_hash', hash('sha256', $endpoint))
            ->where('user_id', $userId)
            ->delete();
        $this->logger->info('Push subscription removed', ['user_id' => $userId, 'deleted' => $deleted]);
        return $deleted > 0;
    }

    public function queue(array $userIds, array $payload): void
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return;
        }
        $this->queue[] = ['userIds' => $userIds, 'payload' => $payload];

        // Send once at the end of the request (batch during webcron polling)
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function(function () {
                try {
                    $this->flush();
                } catch (\Throwable $e) {
                    $this->logger->error('Push flush failed', ['error' => $e->getMessage()]);
                }
            });
        }
    }

    public function flush(): int
    {
        if ($this->queue === []) {
            return 0;
        }
        $queue = $this->queue;
        $this->queue = [];

        $keys = $this->getVapidKeys();
        $webPush = new WebPush([
            'VAPID' => [
                'subject' => $this->subject,
                'publicKey' => $keys['publicKey'],
                'privateKey' => $keys['privateKey'],
            ],
        ], ['TTL' => 86400, 'urgency' => 'normal'],
            client: new \GuzzleHttp\Client(['timeout' => 10]),
            logger: $this->logger
        );

        $byEndpoint = [];
        foreach ($queue as $item) {
            $subscriptions = PushSubscription::whereIn('user_id', $item['userIds'])->get();
            foreach ($subscriptions as $sub) {
                $byEndpoint[$sub->endpoint] = $sub;
                $webPush->queueNotification(
                    Subscription::create([
                        'endpoint' => $sub->endpoint,
                        'publicKey' => $sub->public_key,
                        'authToken' => $sub->auth_token,
                        'contentEncoding' => 'aes128gcm',
                    ]),
                    json_encode($item['payload'], JSON_UNESCAPED_UNICODE)
                );
            }
        }

        $sent = 0;
        foreach ($webPush->flush() as $report) {
            $endpoint = $report->getEndpoint();
            $sub = $byEndpoint[$endpoint] ?? null;
            if ($report->isSuccess()) {
                $sent++;
                $sub?->forceFill(['last_success_at' => date('Y-m-d H:i:s')])->save();
            } elseif ($report->isSubscriptionExpired()) {
                $sub?->delete();
                $this->logger->info('Removed expired push subscription', ['subscription_id' => $sub?->id]);
            } else {
                $this->logger->warning('Push delivery failed', ['reason' => $report->getReason()]);
            }
        }

        $this->logger->info('Push notifications sent', ['sent' => $sent, 'queued_batches' => count($queue)]);
        return $sent;
    }

    /**
     * @return array{publicKey: string, privateKey: string}
     */
    private function getVapidKeys(): array
    {
        $public = $this->settings->getValue(self::KEY_PUBLIC);
        $private = $this->settings->getValue(self::KEY_PRIVATE);

        if (!$public || !$private) {
            $keys = VAPID::createVapidKeys();
            $this->settings->set(self::KEY_PUBLIC, $keys['publicKey']);
            $this->settings->set(self::KEY_PRIVATE, $keys['privateKey'], true);
            $this->logger->info('Generated VAPID keys for Web Push');
            return $keys;
        }

        return ['publicKey' => (string) $public, 'privateKey' => (string) $private];
    }
}
