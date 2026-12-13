<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\User;
use CiInbox\App\Services\PasswordResetService;
use CiInbox\Modules\Smtp\EmailMessage;
use CiInbox\Modules\Smtp\SmtpClientInterface;
use CiInbox\Modules\Smtp\SmtpConfig;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * "Passwort vergessen" must actually send a mail through the SMTP client
 * interface (it used to call methods that do not exist).
 */
final class PasswordResetServiceTest extends TestCase
{
    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Capsule::schema()->create('users', function ($t) {
            $t->id();
            $t->string('email');
            $t->string('name')->nullable();
            $t->string('password_hash')->default('');
            $t->boolean('is_active')->default(true);
            $t->string('oauth_provider')->nullable();
            $t->string('oauth_id')->nullable();
            $t->string('password_reset_token')->nullable();
            $t->timestamp('password_reset_expires_at')->nullable();
            $t->timestamps();
        });
        Capsule::table('users')->insert(['email' => 'anna@example.org', 'name' => 'Anna']);
        $_ENV['APP_URL'] = 'https://inbox.example.org';
    }

    protected function tearDown(): void
    {
        unset($_ENV['APP_URL']);
    }

    public function testSendsResetMailWithLinkToUser(): void
    {
        $sent = null;
        $smtp = $this->createMock(SmtpClientInterface::class);
        $smtp->expects($this->once())->method('connect')->willReturn(true);
        $smtp->expects($this->once())->method('send')
            ->willReturnCallback(function (EmailMessage $m) use (&$sent) {
                $sent = $m;
                return true;
            });
        $smtp->expects($this->once())->method('disconnect');

        $service = new PasswordResetService(new NullLogger(), $smtp, new SmtpConfig('h', 25, 'u', 'p', 'none', 'a@example.org', 'A'));

        $this->assertTrue($service->initiateReset('anna@example.org'));
        $this->assertInstanceOf(EmailMessage::class, $sent);
        $this->assertSame('anna@example.org', $sent->to[0]['email']);
        $this->assertStringContainsString('https://inbox.example.org/reset-password.php?token=', $sent->bodyText);
        $this->assertNotNull(User::first()->password_reset_token);
    }

    public function testTokenIsClearedWhenSendingFails(): void
    {
        $smtp = $this->createMock(SmtpClientInterface::class);
        $smtp->method('send')->willThrowException(new \RuntimeException('smtp down'));

        $service = new PasswordResetService(new NullLogger(), $smtp, new SmtpConfig('h', 25, 'u', 'p', 'none', 'a@example.org', 'A'));
        try {
            $service->initiateReset('anna@example.org');
            $this->fail('expected a user-facing error');
        } catch (\Exception $e) {
            $this->assertStringContainsString('nicht gesendet', $e->getMessage());
        }

        $this->assertNull(User::first()->password_reset_token);
    }
}
