<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Core;

use CiInbox\Core\ClientIp;
use PHPUnit\Framework\TestCase;

final class ClientIpTest extends TestCase
{
    public function testForwardedForIsIgnoredWithoutTrustedProxy(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];

        $this->assertSame('203.0.113.9', ClientIp::from($server, []));
        $this->assertSame('203.0.113.9', ClientIp::from($server, ['10.0.0.1']));
    }

    public function testForwardedForIsUsedBehindTrustedProxy(): void
    {
        $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7, 10.0.0.2'];

        // 6.6.6.6 was sent by the client itself, the last untrusted hop counts
        $this->assertSame('198.51.100.7', ClientIp::from($server, ['10.0.0.0/8']));
    }

    public function testInvalidChainFallsBackToRemoteAddr(): void
    {
        $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => 'nonsense'];

        $this->assertSame('10.0.0.5', ClientIp::from($server, ['10.0.0.5']));
        $this->assertSame('unknown', ClientIp::from([], []));
    }

    public function testCidrMatching(): void
    {
        $this->assertTrue(ClientIp::matchesAny('192.168.1.77', ['192.168.1.0/24']));
        $this->assertFalse(ClientIp::matchesAny('192.168.2.1', ['192.168.1.0/24']));
        $this->assertTrue(ClientIp::matchesAny('10.20.30.40', ['10.16.0.0/12']));
        $this->assertTrue(ClientIp::matchesAny('2001:db8::1', ['2001:db8::/32']));
        $this->assertFalse(ClientIp::matchesAny('2001:db9::1', ['2001:db8::/32']));
        $this->assertFalse(ClientIp::matchesAny('127.0.0.1', ['::1']));
        $this->assertTrue(ClientIp::matchesAny('127.0.0.1', ['127.0.0.1']));
    }
}
