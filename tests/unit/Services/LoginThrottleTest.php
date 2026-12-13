<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Services\LoginThrottle;
use PHPUnit\Framework\TestCase;

final class LoginThrottleTest extends TestCase
{
    private string $dir;
    private int $now = 1_000_000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ci-inbox-throttle-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    private function throttle(): LoginThrottle
    {
        return new LoginThrottle($this->dir, clock: fn (): int => $this->now);
    }

    public function testAccountIsLockedAfterFiveFailuresInTheWindow(): void
    {
        $throttle = $this->throttle();
        $subject = ['login:account' => LoginThrottle::account('Anna@Example.org ')];

        for ($i = 0; $i < 4; $i++) {
            $throttle->hit($subject);
            $this->now += 10;
        }
        $this->assertSame(0, $throttle->retryAfter($subject));

        $throttle->hit($subject);
        $this->assertSame(900 - 40, $throttle->retryAfter($subject), 'until the first failure leaves the window');

        // Same account, other spelling
        $this->assertGreaterThan(0, $throttle->retryAfter(['login:account' => LoginThrottle::account('anna@example.org')]));

        $this->now += 900;
        $this->assertSame(0, $throttle->retryAfter($subject));
    }

    public function testSlowAttemptsAreNotBlockedButOldOnesDoNotReset(): void
    {
        $throttle = $this->throttle();
        $subject = ['login:account' => 'a@b'];

        // one attempt every 4 minutes: at most 4 inside any 15 minute window
        for ($i = 0; $i < 10; $i++) {
            $throttle->hit($subject);
            $this->assertSame(0, $throttle->retryAfter($subject), "attempt {$i}");
            $this->now += 240;
        }
    }

    public function testIpLimitIsIndependentFromAccounts(): void
    {
        $throttle = $this->throttle();

        for ($i = 0; $i < 20; $i++) {
            $throttle->hit(['login:ip' => '198.51.100.7', 'login:account' => "user{$i}@example.org"]);
        }

        $this->assertGreaterThan(0, $throttle->retryAfter(['login:ip' => '198.51.100.7']));
        $this->assertSame(0, $throttle->retryAfter(['login:ip' => '198.51.100.8']));
        $this->assertSame(0, $throttle->retryAfter(['login:account' => 'user1@example.org']));
    }

    public function testClearResetsTheAccount(): void
    {
        $throttle = $this->throttle();
        for ($i = 0; $i < 5; $i++) {
            $throttle->hit(['login:account' => 'a@b']);
        }
        $throttle->clear('login:account', 'a@b');

        $this->assertSame(0, $throttle->retryAfter(['login:account' => 'a@b']));
    }

    public function testNoPersonalDataInFileNames(): void
    {
        $this->throttle()->hit(['login:account' => 'anna@example.org', 'login:ip' => '198.51.100.7']);

        $names = implode(' ', array_map('basename', glob($this->dir . '/*') ?: []));
        $this->assertStringNotContainsString('anna', $names);
        $this->assertStringNotContainsString('198.51', $names);
    }

    public function testUnknownScopeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->throttle()->retryAfter(['nope' => 'x']);
    }
}
