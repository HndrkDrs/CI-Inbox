<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\Email;
use CiInbox\App\Models\Thread;
use CiInbox\App\Models\User;
use CiInbox\App\Services\ThreadStatusService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Business rules for automatic thread status changes.
 * Uses an in-memory SQLite DB with the minimal schema the service touches.
 */
final class ThreadStatusServiceTest extends TestCase
{
    private ThreadStatusService $service;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('users', function ($t) {
            $t->id();
            $t->string('email');
            $t->string('name')->nullable();
            $t->timestamps();
        });
        $schema->create('threads', function ($t) {
            $t->id();
            $t->string('subject')->nullable();
            $t->string('status')->default('open');
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('awaiting_reply_since')->nullable();
            $t->timestamps();
        });
        $schema->create('thread_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('thread_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('assigned_at')->nullable();
        });

        $this->service = new ThreadStatusService(new NullLogger());
    }

    private function makeThread(string $status, bool $assigned = false): Thread
    {
        $thread = new Thread();
        $thread->subject = 'Anfrage';
        $thread->status = $status;
        $thread->save();

        if ($assigned) {
            $user = new User();
            $user->email = 'a@example.org';
            $user->save();
            $thread->assignedUsers()->attach($user->id);
        }
        return $thread->fresh();
    }

    private function email(string $direction): Email
    {
        $email = new Email();
        $email->direction = $direction;
        return $email;
    }

    public function testIncomingReplyReopensClosedThread(): void
    {
        $thread = $this->makeThread('closed');
        $this->service->updateStatusOnNewEmail($thread, $this->email('incoming'));
        $this->assertSame('open', $thread->fresh()->status);
    }

    public function testIncomingReplyReopensClosedAssignedThreadAsAssigned(): void
    {
        $thread = $this->makeThread('closed', true);
        $this->service->updateStatusOnNewEmail($thread, $this->email('incoming'));
        $fresh = $thread->fresh();
        $this->assertSame('assigned', $fresh->status);
        $this->assertNull($fresh->closed_at);
    }

    public function testOwnOutgoingReplyKeepsClosedThreadClosed(): void
    {
        $thread = $this->makeThread('closed');
        $this->service->updateStatusOnNewEmail($thread, $this->email('outgoing'));
        $this->assertSame('closed', $thread->fresh()->status);
    }

    public function testOwnOutgoingReplyDoesNotReopenArchivedThread(): void
    {
        $thread = $this->makeThread('archived');
        $this->service->updateStatusOnNewEmail($thread, $this->email('outgoing'));
        $this->assertSame('archived', $thread->fresh()->status);
    }

    public function testIncomingMailReopensArchivedThread(): void
    {
        $thread = $this->makeThread('archived');
        $this->service->updateStatusOnNewEmail($thread, $this->email('incoming'));
        $this->assertSame('open', $thread->fresh()->status);
    }

    public function testAssignmentMovesOpenThreadToAssigned(): void
    {
        $thread = $this->makeThread('open', true);
        $this->service->updateStatusOnAssignment($thread);
        $this->assertSame('assigned', $thread->fresh()->status);
    }

    public function testWithoutEmailArgumentBehavesAsIncoming(): void
    {
        $thread = $this->makeThread('closed');
        $this->service->updateStatusOnNewEmail($thread);
        $this->assertSame('open', $thread->fresh()->status);
    }
}
