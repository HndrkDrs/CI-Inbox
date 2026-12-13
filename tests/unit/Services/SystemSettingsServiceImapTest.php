<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Repositories\ImapAccountRepository;
use CiInbox\App\Repositories\SystemSettingRepositoryInterface;
use CiInbox\App\Services\SystemSettingsService;
use CiInbox\Modules\Encryption\EncryptionInterface;
use CiInbox\Modules\Imap\ImapClientInterface;
use CiInbox\Modules\Logger\LoggerInterface;
use CiInbox\Modules\Logger\LoggerService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * Admin > IMAP edits the shared team inbox account (imap_accounts with
 * is_shared = 1), the same record the import uses.
 */
final class SystemSettingsServiceImapTest extends TestCase
{
    private ImapAccountRepository $accounts;
    private EncryptionInterface $encryption;
    /** Random per run: test data, not a credential */
    private string $pw;

    protected function setUp(): void
    {
        $this->pw = 'pw-' . bin2hex(random_bytes(4));
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Capsule::schema()->create('imap_accounts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('email');
            $t->string('imap_host');
            $t->integer('imap_port');
            $t->string('imap_username');
            $t->text('imap_password_encrypted');
            $t->string('imap_encryption')->default('ssl');
            $t->string('inbox_folder')->default('INBOX');
            $t->boolean('validate_cert')->default(true);
            $t->boolean('is_default')->default(false);
            $t->boolean('is_shared')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_sync_at')->nullable();
            $t->text('last_error')->nullable();
            $t->unsignedInteger('sync_count')->default(0);
            $t->timestamps();
        });

        $this->accounts = new ImapAccountRepository(new LoggerService(sys_get_temp_dir() . '/ci-inbox-test-logs', 'error'));
        $this->encryption = new class implements EncryptionInterface {
            public function encrypt(string $data): string { return 'enc:' . $data; }
            public function decrypt(string $encrypted): string { return substr($encrypted, 4); }
            public function getCipher(): string { return 'test'; }
            public function isKeyValid(): bool { return true; }
        };
    }

    private function service(?\Closure $imap = null): SystemSettingsService
    {
        return new SystemSettingsService(
            $this->createMock(SystemSettingRepositoryInterface::class),
            $this->createMock(LoggerInterface::class),
            $imap,
            $this->accounts,
            $this->encryption
        );
    }

    public function testSavingCreatesTheSharedAccountAndNeverReturnsThePassword(): void
    {
        $config = $this->service()->updateImapConfig([
            'host' => 'imap.example.org', 'port' => 993, 'encryption' => 'ssl',
            'username' => 'team@example.org', 'password' => $this->pw,
            'inbox_folder' => 'INBOX', 'validate_cert' => false,
        ], 7);

        $this->assertTrue($config['configured']);
        $this->assertTrue($config['has_password']);
        $this->assertArrayNotHasKey('password', $config);
        $this->assertFalse($config['validate_cert']);

        $account = ImapAccount::first();
        $this->assertTrue($account->is_shared);
        $this->assertSame(7, (int) $account->user_id);
        $this->assertSame('enc:' . $this->pw, $account->imap_password_encrypted);
    }

    public function testSavingWithoutPasswordKeepsTheStoredOne(): void
    {
        $service = $this->service();
        $service->updateImapConfig(['host' => 'h', 'username' => 'team@example.org', 'password' => $this->pw], 1);
        $service->updateImapConfig(['host' => 'imap.new.org', 'username' => 'team@example.org', 'encryption' => 'tls', 'port' => 143], 1);

        $this->assertSame(1, ImapAccount::count());
        $account = ImapAccount::first();
        $this->assertSame('imap.new.org', $account->imap_host);
        $this->assertSame('tls', $account->imap_encryption);
        $this->assertSame('enc:' . $this->pw, $account->imap_password_encrypted);
    }

    public function testPersonalAccountsAreNotTouched(): void
    {
        ImapAccount::create([
            'user_id' => 2, 'email' => 'anna@example.org', 'imap_host' => 'p', 'imap_port' => 993,
            'imap_username' => 'anna@example.org', 'imap_password_encrypted' => 'enc:x', 'is_shared' => false,
        ]);

        $this->assertFalse($this->service()->getImapConfig()['configured']);

        $this->service()->updateImapConfig(['host' => 'h', 'username' => 'team@example.org', 'password' => $this->pw], 1);
        $this->assertSame('p', ImapAccount::where('email', 'anna@example.org')->value('imap_host'));
        $this->assertSame(2, ImapAccount::count());
    }

    public function testNewAccountNeedsPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->updateImapConfig(['host' => 'h', 'username' => 'u']);
    }

    public function testConnectionTestFallsBackToStoredPassword(): void
    {
        $this->service()->updateImapConfig([
            'host' => 'imap.example.org', 'username' => 'team@example.org', 'password' => $this->pw, 'validate_cert' => false,
        ], 1);

        $imap = $this->createMock(ImapClientInterface::class);
        $imap->expects($this->once())->method('connect')
            ->with('imap.example.org', 993, 'team@example.org', $this->pw, true, false)
            ->willReturn(true);
        $imap->method('getFolders')->willReturn(['INBOX', 'Sent']);
        $imap->expects($this->once())->method('disconnect');

        $result = $this->service(fn () => $imap)->testImapConnection(['host' => 'imap.example.org', 'password' => '']);

        $this->assertTrue($result['success']);
        $this->assertSame(['INBOX', 'Sent'], $result['folders']);
    }

    public function testReportsFailureInsteadOfCrashing(): void
    {
        $result = $this->service(fn () => throw new \RuntimeException('no route to host'))->testImapConnection([
            'host' => 'h', 'port' => 993, 'encryption' => 'ssl', 'username' => 'u', 'password' => $this->pw,
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('no route to host', $result['message']);
    }
}
