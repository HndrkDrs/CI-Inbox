<?php

declare(strict_types=1);

/**
 * Central session start with hardened cookie settings.
 *
 * php.ini defaults on many shared hosts leave the session cookie readable by
 * JavaScript and without SameSite, which turns any XSS into a session theft
 * and weakens CSRF protection. Every entry point calls this instead of
 * session_start().
 */

if (!function_exists('ci_is_https')) {
    function ci_is_https(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        // Common on shared hosting behind a TLS-terminating proxy
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
}

if (!function_exists('ci_session_start')) {
    function ci_session_start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (!headers_sent()) {
            @ini_set('session.use_strict_mode', '1');
            @ini_set('session.use_only_cookies', '1');
            @ini_set('session.cookie_httponly', '1');
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => ci_is_https(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            // Baseline headers for pages that are not served through Slim
            header('X-Frame-Options: SAMEORIGIN');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: strict-origin-when-cross-origin');
            if (ci_is_https()) {
                header('Strict-Transport-Security: max-age=15552000');
            }
        }

        session_start();
    }
}
