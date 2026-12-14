<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Services\DeviceCookie;
use PHPUnit\Framework\TestCase;

final class DeviceCookieTest extends TestCase
{
    public function testValidCookieIdentifiesDeviceForItsAccountOnly(): void
    {
        $cookies = new DeviceCookie('secret-key');
        $value = $cookies->issue('anna@example.org');

        $device = $cookies->deviceFor($value, 'anna@example.org');
        $this->assertNotNull($device);
        $this->assertSame($device, $cookies->deviceFor($value, 'anna@example.org'));
        $this->assertNull($cookies->deviceFor($value, 'bob@example.org'));
    }

    public function testTamperedOrForeignCookiesAreRejected(): void
    {
        $cookies = new DeviceCookie('secret-key');
        $value = $cookies->issue('anna@example.org');

        $this->assertNull($cookies->deviceFor($value . 'x', 'anna@example.org'));
        $this->assertNull((new DeviceCookie('other-key'))->deviceFor($value, 'anna@example.org'));
        $this->assertNull($cookies->deviceFor('garbage', 'anna@example.org'));
        $this->assertNull($cookies->deviceFor(null, 'anna@example.org'));
    }

    public function testEachIssueIsADifferentDevice(): void
    {
        $cookies = new DeviceCookie('secret-key');
        $this->assertNotSame(
            $cookies->deviceFor($cookies->issue('a@x.org'), 'a@x.org'),
            $cookies->deviceFor($cookies->issue('a@x.org'), 'a@x.org')
        );
    }
}
