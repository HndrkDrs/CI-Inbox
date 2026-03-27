<?php
declare(strict_types=1);

/**
 * CI-Inbox Entry Point
 * 
 * Bootstraps and runs the application using Application class.
 * 
 * Bug Fix: [HIGH] - Favicon 500 Error Prevention
 * Redirects to setup if vendor/ is missing instead of throwing fatal error.
 */

use CiInbox\Core\Application;

// Check if vendor exists BEFORE trying to autoload
$vendorAutoload = __DIR__ . '/../../vendor/autoload.php';
if (!file_exists($vendorAutoload)) {
    // No-cache for redirect responses
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');

    // Redirect to setup/index.php (no wizard.php)
    // Compute base path from current script location
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    $setupPath = ($base === '' || $base === '/') ? '/setup/' : $base . '/setup/';

    header('Location: ' . $setupPath, true, 302);
    exit;
}

// Debug endpoint - only available in development with APP_ENV=development
if (isset($_GET['__debug'])) {
    $appEnv = getenv('APP_ENV') ?: ($_ENV['APP_ENV'] ?? '');
    if ($appEnv === 'development') {
        header('Content-Type: text/plain; charset=utf-8');
        echo "ROOT PUBLIC INDEX\n";
        echo "FILE: " . __FILE__ . "\n";
        echo "MTIME: " . @date('c', @filemtime(__FILE__)) . "\n";
        echo "SCRIPT_NAME: " . ($_SERVER['SCRIPT_NAME'] ?? '') . "\n";
        exit;
    }
    // In production, silently ignore and continue to normal app flow
}

// Autoloader
require_once $vendorAutoload;

// Create and bootstrap application
$app = new Application();
$app->bootstrap();

// Run application
$app->run();
