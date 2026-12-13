<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Services\PushSenderInterface;

/**
 * Records queued push notifications instead of sending them.
 */
final class FakePushSender implements PushSenderInterface
{
    /** @var array<int, array{userIds: int[], payload: array}> */
    public array $sent = [];

    public function queue(array $userIds, array $payload): void
    {
        $this->sent[] = ['userIds' => array_map('intval', $userIds), 'payload' => $payload];
    }

    public function flush(): int
    {
        return count($this->sent);
    }
}
