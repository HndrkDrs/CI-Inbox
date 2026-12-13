<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Modules;

use CiInbox\Modules\Logger\LoggerService;
use PHPUnit\Framework\TestCase;

final class LoggerServiceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ci-logs-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*'));
        rmdir($this->dir);
    }

    private function logContents(): string
    {
        return implode('', array_map('file_get_contents', glob($this->dir . '/app-*.log')));
    }

    public function testLevelFiltersEntriesAndCanBeChangedAtRuntime(): void
    {
        $logger = new LoggerService($this->dir, 'info');
        $logger->debug('hidden-debug');
        $logger->info('visible-info');

        $logger->setLevel('debug');
        $logger->debug('visible-debug');

        $logger->setLevel('nonsense'); // ignored
        $this->assertSame('debug', $logger->getLevel());

        $log = $this->logContents();
        $this->assertStringNotContainsString('hidden-debug', $log);
        $this->assertStringContainsString('visible-info', $log);
        $this->assertStringContainsString('visible-debug', $log);
    }

    public function testHealthCheckFindsTodaysRotatedFile(): void
    {
        $logger = new LoggerService($this->dir, 'info');
        $logger->info('something');

        $health = $logger->getHealthStatus()->toArray();
        $this->assertTrue($health['test_passed']);
    }
}
