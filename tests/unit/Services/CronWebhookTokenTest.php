<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Repositories\SystemSettingRepositoryInterface;
use CiInbox\App\Services\CronMonitorService;
use PHPUnit\Framework\TestCase;
use CiInbox\Modules\Logger\LoggerInterface;

/**
 * The webcron endpoint triggers mail polling from the internet, so it must
 * never accept a well-known default token.
 */
final class CronWebhookTokenTest extends TestCase
{
    protected function setUp(): void
    {
        unset($_ENV['WEBCRON_API_KEY'], $_ENV['WEBCRON_SECRET_TOKEN']);
        putenv('WEBCRON_API_KEY');
        putenv('WEBCRON_SECRET_TOKEN');
    }

    private function service(?string $stored): CronMonitorService
    {
        $repo = $this->createMock(SystemSettingRepositoryInterface::class);
        $repo->method('getValue')->willReturn($stored);
        return new CronMonitorService($this->createMock(LoggerInterface::class), $repo);
    }

    public function testRejectsEverythingWhenNoTokenConfigured(): void
    {
        $service = $this->service(null);
        $this->assertNull($service->getWebhookToken());
        $this->assertFalse($service->isValidWebhookToken('dev-secret-key-12345'));
        $this->assertFalse($service->isValidWebhookToken('your-secret-token-here'));
        $this->assertFalse($service->isValidWebhookToken(''));
        $this->assertFalse($service->isValidWebhookToken(null));
    }

    public function testAcceptsStoredTokenOnly(): void
    {
        $token = str_repeat('a1', 32);
        $service = $this->service($token);
        $this->assertTrue($service->isValidWebhookToken($token));
        $this->assertFalse($service->isValidWebhookToken($token . 'x'));
        $this->assertFalse($service->isValidWebhookToken('dev-secret-key-12345'));
    }

    public function testFallsBackToEnvToken(): void
    {
        $_ENV['WEBCRON_API_KEY'] = 'env-token-0123456789abcdef';
        $service = $this->service(null);
        $this->assertTrue($service->isValidWebhookToken('env-token-0123456789abcdef'));
        unset($_ENV['WEBCRON_API_KEY']);
    }

    public function testTooShortTokenIsIgnored(): void
    {
        $service = $this->service('short');
        $this->assertNull($service->getWebhookToken());
        $this->assertFalse($service->isValidWebhookToken('short'));
    }

    public function testWebhookUrlPointsToExistingRoute(): void
    {
        $_ENV['APP_URL'] = 'https://inbox.example.org/';
        $url = $this->service(null)->buildWebhookUrl('abc');
        $this->assertSame('https://inbox.example.org/webcron/poll?token=abc', $url);
        unset($_ENV['APP_URL']);
    }
}
