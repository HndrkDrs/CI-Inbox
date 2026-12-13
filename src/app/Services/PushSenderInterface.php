<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

/**
 * Transport for push notifications (Web Push in production, fake in tests).
 */
interface PushSenderInterface
{
    /**
     * Queue a notification for all devices of the given users.
     *
     * @param int[] $userIds
     * @param array{title: string, body: string, url: string, tag?: string} $payload
     */
    public function queue(array $userIds, array $payload): void;

    /**
     * Send everything queued. Returns number of successfully delivered messages.
     */
    public function flush(): int;
}
