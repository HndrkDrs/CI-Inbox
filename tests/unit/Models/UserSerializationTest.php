<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Models;

use CiInbox\App\Models\User;
use PHPUnit\Framework\TestCase;

/**
 * Secrets must never end up in API responses via toArray()/JSON.
 */
final class UserSerializationTest extends TestCase
{
    public function testSecretsAreHidden(): void
    {
        $user = new User();
        $user->forceFill([
            'email' => 'a@example.org',
            'password_hash' => 'hash',
            'password_reset_token' => 'reset',
            'oauth_token' => 'oauth',
            'totp_secret' => 'encrypted-secret',
            'backup_codes' => '["x"]',
        ]);

        $json = $user->toArray();
        foreach (['password_hash', 'password_reset_token', 'oauth_token', 'totp_secret', 'backup_codes'] as $field) {
            $this->assertArrayNotHasKey($field, $json, "$field leaked");
        }
        $this->assertSame('a@example.org', $json['email']);
    }
}
