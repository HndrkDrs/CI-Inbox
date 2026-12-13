<?php

declare(strict_types=1);

namespace CiInbox\Core;

/**
 * Client IP for rate limiting and logs.
 *
 * X-Forwarded-For can be set by anyone, so it is only used when the
 * request comes from a proxy listed in TRUSTED_PROXIES (.env, comma
 * separated IPs or CIDR ranges, e.g. "127.0.0.1,10.0.0.0/8"). Otherwise
 * REMOTE_ADDR is the client.
 */
final class ClientIp
{
    /**
     * @param array<string, mixed> $server $_SERVER or PSR-7 server params
     * @param string[]|null $trustedProxies null = read TRUSTED_PROXIES
     */
    public static function from(array $server, ?array $trustedProxies = null): string
    {
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        if ($remote === '') {
            return 'unknown';
        }

        $trusted = $trustedProxies ?? self::configuredProxies();
        if ($trusted === [] || !self::matchesAny($remote, $trusted)) {
            return $remote;
        }

        // Walk the chain from the right; the first hop that is not one of
        // our proxies is the client.
        $chain = array_filter(array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))));
        foreach (array_reverse($chain) as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;
            }
            if (!self::matchesAny($hop, $trusted)) {
                return $hop;
            }
        }

        return $remote;
    }

    /**
     * @return string[]
     */
    private static function configuredProxies(): array
    {
        $value = (string) (Env::get('TRUSTED_PROXIES', '') ?? '');

        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    /**
     * @param string[] $ranges
     */
    public static function matchesAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::matches($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    private static function matches(string $ip, string $range): bool
    {
        [$subnet, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $bits = $bits === null ? $maxBits : (int) $bits;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }
}
