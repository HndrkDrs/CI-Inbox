<?php

declare(strict_types=1);

namespace CiInbox\Core;

/**
 * Read environment values regardless of how they were provided.
 *
 * Shared hosts differ: real env vars land in getenv()/$_SERVER, values from
 * .env are copied into $_ENV by ConfigService (putenv may be disabled).
 */
final class Env
{
    public static function get(string $key, ?string $default = null): ?string
    {
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }
        if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
            return $_SERVER[$key];
        }
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return $value;
        }
        return $default;
    }
}
