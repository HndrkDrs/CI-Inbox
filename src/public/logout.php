<?php
/**
 * Logout Handler
 */

require_once __DIR__ . '/../core/session.php';
ci_session_start();
$_SESSION = [];

if (isset($_COOKIE[session_name()])) {
    setcookie(session_name(), '', time() - 3600, '/');
}

session_destroy();

header('Location: /login.php');
exit;
