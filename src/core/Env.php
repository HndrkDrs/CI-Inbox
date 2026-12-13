<?php

declare(strict_types=1);

namespace CiInbox\Core;

/**
 * Read environment values regardless of how they were provided.
 *
 * Shared hosts differ: real env vars land in getenv()/$_SERVER, values from
 * .env are copied into $_ENV by ConfigService (putenv may be disabled).
 * The .env file is also read here on first use, so values are available
 * even before ConfigService was built (e.g. in DI definitions).
 */
final class Env
{
    private static bool $loaded = false;

    public static function get(string $key, ?string $default = null): ?string
    {
        self::loadDotenv();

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

    private static function loadDotenv(): void
    {
        if (self::$loaded) {
            return;
        }
        self::$loaded = true;

        $file = dirname(__DIR__, 2) . '/.env';
        if (!is_file($file) || !is_readable($file) || !class_exists(\Dotenv\Dotenv::class)) {
            return;
        }

        try {
            $values = \Dotenv\Dotenv::parse((string) file_get_contents($file));
        } catch (\Throwable $e) {
            error_log('Env: cannot parse .env: ' . $e->getMessage());
            return;
        }

        foreach ($values as $name => $value) {
            if (!array_key_exists($name, $_ENV) && $value !== null) {
                $_ENV[$name] = $value;
            }
        }
    }
}
