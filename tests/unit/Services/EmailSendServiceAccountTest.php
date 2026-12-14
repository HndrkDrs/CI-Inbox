<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Repositories\EmailRepositoryInterface;
use CiInbox\App\Repositories\ThreadRepositoryInterface;
use CiInbox\App\Services\EmailSendService;
use CiInbox\Modules\Smtp\SmtpClientInterface;
use CiInbox\Modules\Smtp\SmtpConfig;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Which shared mailbox does a reply go out from?
 */
final class EmailSendServiceAccountTest extends TestCase
{
    private EmailSendService $service;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Capsule::schema()->create('imap_accounts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->default(1);
            $t->string('email');
            $t->boolean('is_default')->default(false);
            $t->boolean('is_shared')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Capsule::schema()->create('threads', function ($t) {
            $t->id();
            $t->unsignedBigInteger('imap_account_id')->nullable();
            $t->timestamps();
        });
        Capsule::schema()->create('emails', function ($t) {
            $t->id();
            $t->unsignedBigInteger('thread_id');
            $t->unsignedBigInteger('imap_account_id')->nullable();
            $t->string('direction')->default('incoming');
            $t->timestamps();
        });

        $this->service = new EmailSendService(
            $this->createMock(SmtpClientInterface::class),
            $this->createMock(EmailRepositoryInterface::class),
            $this->createMock(ThreadRepositoryInterface::class),
            new NullLogger(),
            new SmtpConfig('h', 25, 'u', 'p', 'none', 'a@example.org', 'A')
        );
    }

    private function account(string $email, bool $default = false, bool $active = true, int $userId = 1): int
    {
        return (int) Capsule::table('imap_accounts')->insertGetId([
            'email' => $email, 'is_default' => $default, 'is_active' => $active, 'user_id' => $userId,
        ]);
    }

    public function testUsesAccountTheCustomerWroteTo(): void
    {
        $this->account('info@example.org', true);
        $support = $this->account('support@example.org');
        Capsule::table('emails')->insert(['thread_id' => 7, 'imap_account_id' => $support, 'direction' => 'incoming']);

        $this->assertSame($support, $this->service->resolveImapAccountId(7));
    }

    public function testExplicitAccountWins(): void
    {
        $info = $this->account('info@example.org', true);
        $support = $this->account('support@example.org');
        Capsule::table('emails')->insert(['thread_id' => 7, 'imap_account_id' => $support, 'direction' => 'incoming']);

        $this->assertSame($info, $this->service->resolveImapAccountId(7, $info));
    }

    public function testUnknownExplicitAccountFallsBack(): void
    {
        $info = $this->account('info@example.org', true);
        $this->assertSame($info, $this->service->resolveImapAccountId(7, 999));
    }

    public function testFallsBackToDefaultAccount(): void
    {
        $this->account('alt@example.org');
        $default = $this->account('info@example.org', true);
        $this->assertSame($default, $this->service->resolveImapAccountId(7));
    }

    public function testNoAccountThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->service->resolveImapAccountId(7);
    }

    public function testUserCannotReplyFromSomeoneElsesPrivateAccount(): void
    {
        $shared = $this->account('info@example.org', true, true, 1);
        $private = $this->account('anna@example.org', false, true, 2);
        Capsule::table('emails')->insert(['thread_id' => 7, 'imap_account_id' => $shared, 'direction' => 'incoming']);

        // user 3 asks for Anna's private account -> falls back to thread account
        $this->assertSame($shared, $this->service->resolveImapAccountId(7, $private, 3));
        // Anna herself may use it
        $this->assertSame($private, $this->service->resolveImapAccountId(7, $private, 2));
    }

    public function testThreadMailboxWins(): void
    {
        $this->account('info@example.org', true);
        $kasse = (int) Capsule::table('imap_accounts')->insertGetId(['email' => 'kasse@example.org', 'is_shared' => true]);
        Capsule::table('threads')->insert(['id' => 7, 'imap_account_id' => $kasse]);

        $this->assertSame($kasse, $this->service->resolveImapAccountId(7));
    }

    public function testNewEmailUsesOwnOrSharedAccountOnly(): void
    {
        $shared = $this->account('info@example.org', true, true, 1);
        $private = $this->account('anna@example.org', false, true, 2);

        $this->assertSame($shared, $this->service->resolveSendAccountId($private, 3));
        $this->assertSame($private, $this->service->resolveSendAccountId($private, 2));
        $this->assertSame($shared, $this->service->resolveSendAccountId(null, 3));
    }
}
