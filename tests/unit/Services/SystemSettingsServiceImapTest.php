<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Repositories\SystemSettingRepositoryInterface;
use CiInbox\App\Services\SystemSettingsService;
use CiInbox\Modules\Imap\ImapClientInterface;
use PHPUnit\Framework\TestCase;
use CiInbox\Modules\Logger\LoggerInterface;

/**
 * "Verbindung testen" in the IMAP admin settings used to call a constructor
 * and methods that do not exist and always failed.
 */
final class SystemSettingsServiceImapTest extends TestCase
{
    public function testConnectsWithGivenSettingsAndListsFolders(): void
    {
        $imap = $this->createMock(ImapClientInterface::class);
        $imap->expects($this->once())->method('connect')
            ->with('imap.example.org', 993, 'team@example.org', 'secret', true)
            ->willReturn(true);
        $imap->method('getFolders')->willReturn(['INBOX', 'Sent']);
        $imap->expects($this->once())->method('disconnect');

        $service = new SystemSettingsService(
            $this->createMock(SystemSettingRepositoryInterface::class),
            $this->createMock(LoggerInterface::class),
            fn () => $imap
        );

        $result = $service->testImapConnection([
            'host' => 'imap.example.org', 'port' => '993', 'ssl' => true,
            'username' => 'team@example.org', 'password' => 'secret',
        ]);

        $this->assertTrue($result['success']);
        $this->assertSame(['INBOX', 'Sent'], $result['folders']);
    }

    public function testReportsFailureInsteadOfCrashing(): void
    {
        $service = new SystemSettingsService(
            $this->createMock(SystemSettingRepositoryInterface::class),
            $this->createMock(LoggerInterface::class),
            fn () => throw new \RuntimeException('IMAP extension not available')
        );

        $result = $service->testImapConnection([
            'host' => 'h', 'port' => 993, 'ssl' => true, 'username' => 'u', 'password' => 'p',
        ]);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('IMAP extension not available', $result['message']);
    }
}
