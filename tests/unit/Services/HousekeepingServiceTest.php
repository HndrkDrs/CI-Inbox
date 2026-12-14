<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use Carbon\Carbon;
use CiInbox\App\Models\Thread;
use CiInbox\App\Services\HousekeepingService;
use CiInbox\App\Services\PushSenderInterface;
use CiInbox\Tests\Unit\Support\FakeSettings;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Reminders, auto-archive and retention.
 */
final class HousekeepingServiceTest extends TestCase
{
    use MigratedDatabase;

    private FakeSettings $settings;
    /** @var array<int, array{users: int[], payload: array<string, mixed>}> */
    private array $pushed = [];
    private HousekeepingService $service;
    private int $anna;
    private int $bob;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $this->makeUser('admin@example.org', 'admin');
        $this->anna = $this->makeUser('anna@example.org');
        $this->bob = $this->makeUser('bob@example.org');
        $this->settings = new FakeSettings();
        $push = new class ($this->pushed) implements PushSenderInterface {
            public function __construct(private array &$log)
            {
            }
            public function queue(array $userIds, array $payload): void
            {
                $this->log[] = ['users' => $userIds, 'payload' => $payload];
            }
            public function flush(): int
            {
                return 0;
            }
        };
        $this->service = new HousekeepingService($this->settings, $push, new NullLogger());
    }

    private function waiting(Thread $thread, int $days): void
    {
        Thread::where('id', $thread->id)->update(['awaiting_reply_since' => Carbon::now()->subDays($days)]);
    }

    public function testRemindsOncePerWaitingPeriod(): void
    {
        $old = $this->makeThread('Anmeldung Sommerfest');
        $fresh = $this->makeThread('Frage von heute');
        $this->waiting($old, 4);
        $this->waiting($fresh, 1);

        $this->assertSame(1, $this->service->sendReminders());
        $this->assertCount(3, $this->pushed); // admin, Anna, Bob: unassigned, mailbox for all
        $this->assertSame('Seit 3 Tagen unbeantwortet', $this->pushed[0]['payload']['title']);
        $this->assertSame('Anmeldung Sommerfest', $this->pushed[0]['payload']['body']);

        // Same waiting period: no second reminder
        $this->pushed = [];
        $this->assertSame(0, $this->service->sendReminders());

        // Customer writes again after our reply: new waiting period, new reminder
        $this->waiting($old, 3);
        Thread::where('id', $old->id)->update(['reminded_at' => Carbon::now()->subDays(5)]);
        $this->assertSame(1, $this->service->sendReminders(Carbon::now()->addMinute()));
    }

    public function testAssignedThreadRemindsOnlyAssignees(): void
    {
        $thread = $this->makeThread('Rechnung', null, ['status' => 'assigned']);
        Capsule::table('thread_assignments')->insert(['thread_id' => $thread->id, 'user_id' => $this->anna]);
        $this->waiting($thread, 10);

        $this->service->sendReminders();
        $this->assertSame([[$this->anna]], array_column($this->pushed, 'users'));
    }

    public function testNoReminderForClosedOrWhenOff(): void
    {
        $closed = $this->makeThread('Erledigt');
        $this->waiting($closed, 10);
        Thread::where('id', $closed->id)->update(['status' => 'closed']);
        $this->assertSame(0, $this->service->sendReminders());

        $open = $this->makeThread('Offen');
        $this->waiting($open, 10);
        $this->settings->values['housekeeping.reminder_days'] = 0;
        $this->assertSame(0, $this->service->sendReminders());
    }

    public function testClosingSetsClosedAtAndEndsWaiting(): void
    {
        $thread = $this->makeThread('Danke!');
        $this->waiting($thread, 2);
        $thread = Thread::find($thread->id);
        $thread->status = 'closed';
        $thread->save();
        $this->assertNotNull($thread->fresh()->closed_at);
        $this->assertNull($thread->fresh()->awaiting_reply_since);

        $thread->status = 'open';
        $thread->save();
        $this->assertNull($thread->fresh()->closed_at);
    }

    public function testArchivesClosedThreadsAfterDays(): void
    {
        $old = $this->makeThread('Alt erledigt', null, ['status' => 'closed']);
        $new = $this->makeThread('Neu erledigt', null, ['status' => 'closed']);
        Thread::where('id', $old->id)->update(['closed_at' => Carbon::now()->subDays(20)]);

        $this->assertSame(1, $this->service->archiveClosed());
        $this->assertSame('archived', $old->fresh()->status);
        $this->assertNotNull($old->fresh()->closed_at);
        $this->assertSame('closed', $new->fresh()->status);
    }

    public function testDeletesExpiredArchivedThreadsWithMails(): void
    {
        $expired = $this->makeThread('2023', null, ['status' => 'archived', 'last_message_at' => Carbon::now()->subMonths(25)]);
        $kept = $this->makeThread('Offen aber alt', null, ['last_message_at' => Carbon::now()->subMonths(30)]);
        Capsule::table('internal_notes')->insert(['thread_id' => $expired->id, 'content' => 'Notiz', 'type' => 'note']);

        $this->assertSame(0, $this->service->deleteExpired(), 'off by default');

        $this->settings->values['housekeeping.delete_after_months'] = 24;
        $this->assertSame(1, $this->service->deleteExpired());
        $this->assertNull(Thread::find($expired->id));
        $this->assertSame(0, Capsule::table('internal_notes')->where('thread_id', $expired->id)->count());
        $this->assertNotNull(Thread::find($kept->id));
    }

    public function testSettingsValidation(): void
    {
        $this->assertSame(['reminder_days' => 5, 'archive_after_days' => 14, 'delete_after_months' => 0],
            $this->service->saveSettings(['reminder_days' => '5']));

        $this->expectException(\InvalidArgumentException::class);
        $this->service->saveSettings(['delete_after_months' => -1]);
    }
}
