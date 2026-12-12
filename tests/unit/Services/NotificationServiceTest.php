<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\Email;
use CiInbox\App\Models\Thread;
use CiInbox\App\Services\NotificationService;
use CiInbox\App\Services\PushSenderInterface;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class NotificationServiceTest extends TestCase
{
    private FakePushSender $sender;
    private NotificationService $service;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Capsule::schema()->create('users', function ($t) {
            $t->id();
            $t->string('email');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Capsule::schema()->create('threads', function ($t) {
            $t->id();
            $t->string('subject')->nullable();
            $t->string('status')->default('open');
            $t->timestamps();
        });
        Capsule::schema()->create('thread_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('thread_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('assigned_at')->nullable();
        });

        foreach (['anna@x.org' => true, 'ben@x.org' => true, 'old@x.org' => false] as $mail => $active) {
            Capsule::table('users')->insert(['email' => $mail, 'is_active' => $active]);
        }
        Capsule::table('threads')->insert(['id' => 1, 'subject' => 'Raumanfrage']);

        $this->sender = new FakePushSender();
        $this->service = new NotificationService($this->sender, new NullLogger());
    }

    private function email(string $direction = 'incoming', ?string $sentAt = null): Email
    {
        $e = new Email();
        $e->thread_id = 1;
        $e->direction = $direction;
        $e->from_name = 'Max Muster';
        $e->sent_at = $sentAt ?? date('Y-m-d H:i:s');
        return $e;
    }

    public function testUnassignedThreadNotifiesWholeActiveTeam(): void
    {
        $this->service->onIncomingEmail($this->email());
        $this->assertSame([1, 2], $this->sender->sent[0]['userIds']);
        $this->assertSame('Max Muster', $this->sender->sent[0]['payload']['title']);
        $this->assertSame('/inbox.php?thread=1', $this->sender->sent[0]['payload']['url']);
    }

    public function testAssignedThreadNotifiesOnlyAssignees(): void
    {
        Capsule::table('thread_assignments')->insert(['thread_id' => 1, 'user_id' => 2]);
        $this->service->onIncomingEmail($this->email());
        $this->assertSame([2], $this->sender->sent[0]['userIds']);
    }

    public function testOutgoingMailNotifiesNobody(): void
    {
        $this->service->onIncomingEmail($this->email('outgoing'));
        $this->assertSame([], $this->sender->sent);
    }

    public function testBacklogImportNotifiesNobody(): void
    {
        $this->service->onIncomingEmail($this->email('incoming', date('Y-m-d H:i:s', time() - 3 * 86400)));
        $this->assertSame([], $this->sender->sent);
    }

    public function testAssignmentNotifiesNewAssigneesButNotTheAssigner(): void
    {
        $this->service->onThreadAssigned(Thread::find(1), [1, 2], 1);
        $this->assertSame([2], $this->sender->sent[0]['userIds']);
        $this->assertSame('Raumanfrage', $this->sender->sent[0]['payload']['body']);
    }

    public function testSelfAssignmentNotifiesNobody(): void
    {
        $this->service->onThreadAssigned(Thread::find(1), [1], 1);
        $this->assertSame([], $this->sender->sent);
    }
}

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
