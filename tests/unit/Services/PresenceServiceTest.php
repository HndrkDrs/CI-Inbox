<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use Carbon\Carbon;
use CiInbox\App\Services\PresenceService;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Collision warning: who else has a thread open or is replying.
 */
final class PresenceServiceTest extends TestCase
{
    use MigratedDatabase;

    public function testOthersAreListedUntilTheyLeaveOrTimeOut(): void
    {
        $this->migrateDatabase();
        $anna = $this->makeUser('anna@example.org');
        $bob = $this->makeUser('bob@example.org');
        $thread = $this->makeThread('Anfrage')->id;
        $presence = new PresenceService();
        $now = Carbon::parse('2026-12-14 10:00:00');

        $this->assertSame([], $presence->ping($thread, $anna, 'composing', $now));
        $this->assertSame(
            [['user_id' => $anna, 'name' => 'Anna', 'state' => 'composing']],
            $presence->ping($thread, $bob, 'viewing', $now)
        );

        // Anna's last ping is older than ACTIVE_SECONDS: no longer shown
        $later = $now->copy()->addSeconds(PresenceService::ACTIVE_SECONDS + 1);
        $this->assertSame([], $presence->others($thread, $bob, $later));

        // Leaving removes the entry right away
        $presence->ping($thread, $anna, 'viewing', $later);
        $presence->ping($thread, $anna, 'left', $later);
        $this->assertSame([], $presence->others($thread, $bob, $later));
    }
}
