<?php

/**
 * Router for PHP's built-in dev server, mirrors src/public/.htaccess:
 * existing files are served directly, everything else goes to index.php.
 *
 * Usage: php -S localhost:8080 -t src/public scripts/dev-router.php
 */

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = realpath(__DIR__ . '/../src/public' . $path);
$public = realpath(__DIR__ . '/../src/public');

if ($file !== false && str_starts_with($file, $public)) {
    if (is_file($file)) {
        return false; // let the built-in server handle it (incl. .php files)
    }
    if (is_dir($file) && is_file($file . '/index.php') && $path !== '/') {
        return false;
    }
}

require $public . '/index.php';
