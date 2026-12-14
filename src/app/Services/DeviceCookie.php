<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

/**
 * Device cookies against account lockout (OWASP "device cookies").
 *
 * After a successful login the browser gets a signed cookie naming the
 * account. A login attempt that carries a valid cookie for that account is
 * counted on its own per-device counter instead of the account counter, so
 * someone who knows an address can lock out unknown browsers, but not the
 * team member on a browser that has logged in before.
 *
 * Cookie value: base64url(account|nonce).hmac  (signed with ENCRYPTION_KEY)
 */
final class DeviceCookie
{
    public const NAME = 'ci_device';
    private const LIFETIME = 180 * 86400;

    public function __construct(private string $secret)
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('DeviceCookie needs a secret');
        }
    }

    /**
     * Build a new cookie value for an account.
     */
    public function issue(string $account): string
    {
        $payload = rtrim(strtr(base64_encode($account . '|' . bin2hex(random_bytes(12))), '+/', '-_'), '=');

        return $payload . '.' . $this->sign($payload);
    }

    /**
     * Device id (stable per cookie) if the cookie is valid for this account.
     */
    public function deviceFor(?string $cookie, string $account): ?string
    {
        if ($cookie === null || !str_contains($cookie, '.')) {
            return null;
        }
        [$payload, $mac] = explode('.', $cookie, 2);
        if (!hash_equals($this->sign($payload), $mac)) {
            return null;
        }
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        if ($decoded === false || !str_contains($decoded, '|')) {
            return null;
        }
        [$cookieAccount, $nonce] = explode('|', $decoded, 2);

        return hash_equals($account, $cookieAccount) ? $account . '|' . $nonce : null;
    }

    /**
     * Send the cookie (HttpOnly, SameSite=Lax, Secure on HTTPS).
     */
    public function send(string $account): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::NAME, $this->issue($account), [
            'expires' => time() + self::LIFETIME,
            'path' => '/',
            'secure' => (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Instance with the installation's key, or null if none is configured.
     */
    public static function fromEnv(): ?self
    {
        $key = (string) \CiInbox\Core\Env::get('ENCRYPTION_KEY', '');

        return $key === '' ? null : new self($key);
    }

    private function sign(string $payload): string
    {
        return hash_hmac('sha256', 'device-cookie|' . $payload, $this->secret);
    }
}
