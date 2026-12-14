<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Support;

use CiInbox\Modules\Encryption\EncryptionInterface;

/**
 * Reversible stand-in: "enc:" prefix, so tests can see what was encrypted.
 */
final class FakeEncryption implements EncryptionInterface
{
    public function encrypt(string $data): string
    {
        return 'enc:' . $data;
    }

    public function decrypt(string $encrypted): string
    {
        return str_starts_with($encrypted, 'enc:') ? substr($encrypted, 4) : $encrypted;
    }

    public function getCipher(): string
    {
        return 'fake';
    }

    public function isKeyValid(): bool
    {
        return true;
    }
}
