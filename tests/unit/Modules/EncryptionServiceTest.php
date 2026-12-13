<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Modules;

use CiInbox\Modules\Config\ConfigInterface;
use CiInbox\Modules\Encryption\EncryptionService;
use CiInbox\Modules\Encryption\Exceptions\EncryptionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EncryptionServiceTest extends TestCase
{
    private function service(string $key): EncryptionService
    {
        $config = $this->createStub(ConfigInterface::class);
        $config->method('getString')->willReturn($key);
        return new EncryptionService($config);
    }

    public static function validKeys(): array
    {
        $raw = random_bytes(32);
        return [
            'hex (.env.example)' => [bin2hex($raw)],
            'base64 (setup wizard)' => [base64_encode($raw)],
            'base64: prefix' => ['base64:' . base64_encode($raw)],
        ];
    }

    #[DataProvider('validKeys')]
    public function testRoundTripWithSupportedKeyFormats(string $key): void
    {
        $service = $this->service($key);
        $secret = 'IMAP-Passwort mit Ümlauten & Sonderzeichen €';

        $encrypted = $service->encrypt($secret);

        $this->assertNotSame($secret, $encrypted);
        $this->assertStringNotContainsString('Passwort', $encrypted);
        $this->assertSame($secret, $service->decrypt($encrypted));
    }

    public function testSameInputGivesDifferentCiphertext(): void
    {
        $service = $this->service(bin2hex(random_bytes(32)));
        $this->assertNotSame($service->encrypt('x'), $service->encrypt('x'));
    }

    public function testDecryptWithOtherKeyFails(): void
    {
        $encrypted = $this->service(bin2hex(random_bytes(32)))->encrypt('secret');

        $this->expectException(EncryptionException::class);
        $this->service(bin2hex(random_bytes(32)))->decrypt($encrypted);
    }

    public function testShortKeyIsRejected(): void
    {
        $this->expectException(EncryptionException::class);
        $this->service(base64_encode(random_bytes(16)));
    }
}
