<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\Thread;
use CiInbox\App\Services\MailboxAccess;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * Who sees which team mailbox.
 */
final class MailboxAccessTest extends TestCase
{
    use MigratedDatabase;

    private int $info;
    private int $kasse;
    private int $anna;
    private int $bob;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $this->makeUser('admin@example.org', 'admin');
        $this->anna = $this->makeUser('anna@example.org');
        $this->bob = $this->makeUser('bob@example.org');
        $this->info = $this->makeMailbox('info@example.org');
        $this->kasse = $this->makeMailbox('kasse@example.org');
        // Kasse: only Anna
        Capsule::table('imap_account_user')->insert(['imap_account_id' => $this->kasse, 'user_id' => $this->anna]);
    }

    public function testMailboxWithoutMembersIsVisibleToAll(): void
    {
        $access = new MailboxAccess();
        $this->assertSame([$this->info], $access->visibleMailboxIds($this->bob, 'user'));
        $this->assertSame([$this->info, $this->kasse], $access->visibleMailboxIds($this->anna, 'user'));
        $this->assertNull($access->visibleMailboxIds($this->bob, 'admin'));
    }

    public function testThreadVisibility(): void
    {
        $kasseThread = $this->makeThread('Rechnung', $this->kasse);
        $manual = $this->makeThread('Notiz');
        $access = new MailboxAccess();

        $this->assertFalse($access->canSeeThread($this->bob, 'user', $kasseThread->id));
        $this->assertTrue($access->canSeeThread($this->anna, 'user', $kasseThread->id));
        $this->assertTrue($access->canSeeThread($this->bob, 'admin', $kasseThread->id));
        $this->assertTrue($access->canSeeThread($this->bob, 'user', $manual->id), 'threads without mailbox are shared');
        $this->assertTrue($access->canSeeThread($this->bob, 'user', 999), 'unknown ids pass (404 from controller)');
    }

    public function testScopeThreadsFiltersQuery(): void
    {
        $this->makeThread('A', $this->info);
        $this->makeThread('B', $this->kasse);
        $this->makeThread('C');

        $query = Thread::query();
        (new MailboxAccess())->scopeThreads($query, $this->bob, 'user');
        $this->assertSame(['A', 'C'], $query->orderBy('subject')->pluck('subject')->all());
    }
}
