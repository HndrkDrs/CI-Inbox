<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Services\SentFolderService;
use CiInbox\App\Services\TeamMailboxService;
use CiInbox\Modules\Imap\ImapClientInterface;
use CiInbox\Tests\Unit\Support\FakeEncryption;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SentFolderServiceTest extends TestCase
{
    use MigratedDatabase;

    /** @var ImapClientInterface&\PHPUnit\Framework\MockObject\MockObject */
    private ImapClientInterface $imap;
    private SentFolderService $service;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $this->imap = $this->createMock(ImapClientInterface::class);
        $factory = fn () => $this->imap;
        $this->service = new SentFolderService(
            new TeamMailboxService(new FakeEncryption(), new NullLogger(), $factory),
            $factory,
            new NullLogger()
        );
    }

    public function testDetectsFolderOnceAndAppendsAsSeen(): void
    {
        $id = $this->makeMailbox('kasse@verein.de', ['imap_password_encrypted' => 'enc:pw']);
        $this->imap->expects($this->once())->method('connect')
            ->with('imap.example.org', 993, 'kasse@verein.de', 'pw');
        $this->imap->expects($this->once())->method('findSentFolder')->willReturn('Gesendet');
        $this->imap->expects($this->once())->method('appendMessage')->with('Gesendet', 'MIME', ['\\Seen']);

        $this->assertNull($this->service->store($id, 'MIME'));
        $this->assertSame('Gesendet', ImapAccount::find($id)->sent_folder);
    }

    public function testFailureIsReturnedNotThrown(): void
    {
        $id = $this->makeMailbox('kasse@verein.de');
        $this->imap->method('findSentFolder')->willReturn(null);

        $this->assertSame('Kein Gesendet-Ordner gefunden', $this->service->store($id, 'MIME'));
    }

    public function testSkipsOAuthAndDisabledMailboxes(): void
    {
        $oauth = $this->makeMailbox('a@verein.de', ['auth_type' => 'oauth', 'oauth_provider' => 'microsoft']);
        $off = $this->makeMailbox('b@verein.de', ['save_to_sent' => false]);
        $this->imap->expects($this->never())->method('connect');

        $this->assertNull($this->service->store($oauth, 'MIME'));
        $this->assertNull($this->service->store($off, 'MIME'));
        $this->assertNull($this->service->store(null, 'MIME'));
    }
}
