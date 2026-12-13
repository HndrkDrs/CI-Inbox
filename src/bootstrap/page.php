<?php

declare(strict_types=1);

/**
 * Bootstrap for the standalone PHP pages in src/public (inbox.php,
 * settings.php, admin-settings.php, login.php, ...). The JSON API runs
 * through Slim (src/public/index.php) and its middleware instead.
 *
 * Usage at the top of a page:
 *
 *   require_once __DIR__ . '/../bootstrap/page.php';
 *   $currentUser = ci_require_user();          // or ci_require_user(admin: true)
 *
 * Loads the autoloader, asset versioning and i18n, starts the hardened
 * session and makes sure a CSRF token exists.
 */

require_once __DIR__ . '/../../vendor/autoload.php'; // also loads src/core/session.php
require_once __DIR__ . '/../config/version.php';
require_once __DIR__ . '/../config/i18n.php';

use CiInbox\App\Models\User;
use CiInbox\Core\Container;

/** Inactivity timeout, same as AuthMiddleware (8 hours) */
const CI_SESSION_TIMEOUT = 28800;

ci_session_start();
ci_csrf_token();

/**
 * The session's CSRF token (created on first use). Pages put it into
 * <meta name="csrf-token"> and forms; the API checks it in CsrfMiddleware.
 */
function ci_csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function ci_redirect(string $location): never
{
    header('Location: ' . $location);
    exit;
}

/**
 * Boot the database (Eloquent) through the DI container.
 */
function ci_boot_database(): void
{
    Container::getInstance()->get('database');
}

/**
 * Require a logged-in, active user (optionally an admin), or redirect to the
 * login page. Applies the same checks as AuthMiddleware does for the API:
 * inactivity timeout, account still exists and is active, role read fresh
 * from the database. Also initialises i18n in the user's language.
 */
function ci_require_user(bool $admin = false): User
{
    $userId = (int) ($_SESSION['user_id'] ?? 0);
    if ($userId === 0 || empty($_SESSION['user_email'])) {
        ci_redirect('/login.php');
    }

    $lastActivity = (int) ($_SESSION['last_activity'] ?? time());
    if (time() - $lastActivity > CI_SESSION_TIMEOUT) {
        ci_end_session();
        ci_redirect('/login.php');
    }
    $_SESSION['last_activity'] = time();

    ci_boot_database();
    $user = User::find($userId);
    if (!$user || !$user->is_active) {
        ci_end_session();
        ci_redirect('/login.php');
    }

    $_SESSION['user_role'] = (string) $user->role;
    if ($admin && $user->role !== 'admin') {
        ci_redirect('/inbox.php');
    }

    $_SESSION['user_lang'] = $user->language ?? 'de';
    i18n_init($_SESSION['user_lang']);

    return $user;
}

/**
 * Redirect away from guest-only pages (login, password reset) when the
 * visitor is already logged in.
 */
function ci_redirect_if_logged_in(): void
{
    if (!empty($_SESSION['user_id'])) {
        ci_redirect('/inbox.php');
    }
}

function ci_end_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies') && !headers_sent()) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $params['path'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Avatar initials: "Demo User" -> "DU", "Anna" -> "AN", falls back to the
 * e-mail address. Multibyte-safe ("Ölaf Ünal" -> "ÖÜ").
 */
function ci_initials(?string $name, ?string $email = null): string
{
    $name = trim((string) $name);
    if ($name === '') {
        $name = trim((string) $email);
    }
    if ($name === '') {
        return '?';
    }
    $parts = preg_split('/\s+/u', $name) ?: [$name];
    if (count($parts) > 1) {
        return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr((string) end($parts), 0, 1));
    }
    return mb_strtoupper(mb_substr($name, 0, 2));
}
