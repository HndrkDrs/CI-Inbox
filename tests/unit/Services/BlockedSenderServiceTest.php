<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Services\BlockedSenderService;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Digitales Hausrecht": block addresses or domains.
 */
final class BlockedSenderServiceTest extends TestCase
{
    use MigratedDatabase;

    private BlockedSenderService $service;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $this->makeUser('admin@example.org', 'admin');
        $this->makeMailbox('info@verein.example');
        $this->service = new BlockedSenderService(new NullLogger());
    }

    public function testNormalize(): void
    {
        $this->assertSame('spam@example.com', BlockedSenderService::normalize(' Spam@Example.com '));
        $this->assertSame('@example.com', BlockedSenderService::normalize('@EXAMPLE.com'));
        $this->assertNull(BlockedSenderService::normalize('example.com'));
        $this->assertNull(BlockedSenderService::normalize('@'));
    }

    public function testMatchesAddressAndDomain(): void
    {
        $this->service->add('troll@example.com', 'beleidigend', 1);
        $this->service->add('@spam.example', null, 1);

        $this->assertSame('troll@example.com', $this->service->match('Troll@example.com'));
        $this->assertSame('@spam.example', $this->service->match('any@spam.example'));
        $this->assertNull($this->service->match('friend@example.com'));
        $this->assertNull($this->service->match('x@sub.spam.example'), 'subdomains are separate');
    }

    public function testOwnMailboxCannotBeBlocked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->add('@verein.example', null, 1);
    }

    public function testBlockingAThreadSenderArchivesIt(): void
    {
        $thread = $this->makeThread('Werbung');
        Capsule::table('emails')->insert([
            'thread_id' => $thread->id, 'imap_account_id' => 1, 'message_id' => '<w@x>', 'subject' => 'Werbung',
            'from_email' => 'News@Shop.example', 'to_addresses' => '[]', 'direction' => 'incoming', 'sent_at' => '2026-12-01 10:00:00',
        ]);

        $this->assertSame('@shop.example', $this->service->blockThreadSender($thread->id, 'domain', null, 1));
        $this->assertSame('archived', $thread->fresh()->status);
        $this->assertCount(1, $this->service->list());
        $this->assertTrue($this->service->remove((int) $this->service->list()[0]['id']));
        $this->assertNull($this->service->match('news@shop.example'));
    }
}
