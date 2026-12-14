<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Services\TeamMailboxService;
use CiInbox\Modules\Imap\ImapClientInterface;
use CiInbox\Tests\Unit\Support\FakeEncryption;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Admin > Team-Postfächer.
 */
final class TeamMailboxServiceTest extends TestCase
{
    use MigratedDatabase;

    private TeamMailboxService $service;
    private int $admin;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $this->admin = $this->makeUser('admin@verein.de', 'admin');
        $this->service = new TeamMailboxService(
            new FakeEncryption(),
            new NullLogger(),
            fn () => $this->createMock(ImapClientInterface::class)
        );
    }

    public function testCreatesPasswordMailboxWithMembersAndOwnSmtp(): void
    {
        $anna = $this->makeUser('anna@verein.de');
        $m = $this->service->save(null, [
            'email' => 'kasse@verein.de', 'name' => 'Kasse',
            'imap_host' => 'imap.verein.de', 'imap_password' => 'geheim',
            'smtp_host' => 'smtp.verein.de', 'smtp_username' => 'kasse@verein.de', 'smtp_password' => 's-geheim',
            'user_ids' => [$anna, 999],
        ], $this->admin);

        $this->assertSame('Kasse', $m['label']);
        $this->assertSame('kasse@verein.de', $m['imap_username'], 'username defaults to the address');
        $this->assertSame([$anna], $m['user_ids'], 'unknown users are ignored');
        $this->assertTrue($m['has_smtp_password']);
        $this->assertArrayNotHasKey('imap_password_encrypted', $m);

        $row = ImapAccount::find($m['id']);
        $this->assertTrue($row->is_shared);
        $this->assertSame('enc:geheim', $row->imap_password_encrypted);
        $this->assertSame('enc:s-geheim', $row->smtp_password_encrypted);
    }

    public function testNewPasswordMailboxNeedsPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->save(null, ['email' => 'info@verein.de', 'imap_host' => 'imap.verein.de'], $this->admin);
    }

    public function testOAuthMailboxGetsProviderServersAndLosesTokensWhenAddressChanges(): void
    {
        $m = $this->service->save(null, ['email' => 'info@verein.de', 'auth_type' => 'oauth', 'oauth_provider' => 'google'], $this->admin);
        $this->assertSame('imap.gmail.com', $m['imap_host']);
        $this->assertFalse($m['oauth_connected']);

        ImapAccount::where('id', $m['id'])->update(['oauth_refresh_token_encrypted' => 'enc:RT']);
        $m = $this->service->save($m['id'], ['name' => 'Info'], $this->admin);
        $this->assertTrue($m['oauth_connected'], 'editing the name keeps the sign-in');

        $m = $this->service->save($m['id'], ['email' => 'kontakt@verein.de'], $this->admin);
        $this->assertFalse($m['oauth_connected'], 'another address needs a new sign-in');
    }

    public function testMailboxWithConversationsCannotBeDeleted(): void
    {
        $m = $this->service->save(null, ['email' => 'info@verein.de', 'imap_host' => 'h', 'imap_password' => 'p'], $this->admin);
        $this->makeThread('Anfrage', $m['id']);

        $this->expectException(\RuntimeException::class);
        $this->service->delete($m['id']);
    }

    public function testEmptyMailboxCanBeDeleted(): void
    {
        $m = $this->service->save(null, ['email' => 'info@verein.de', 'imap_host' => 'h', 'imap_password' => 'p'], $this->admin);
        $this->service->delete($m['id']);
        $this->assertSame([], $this->service->list());
    }
}
