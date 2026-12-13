<?php

/**
 * Migration Runner (CLI)
 *
 * Runs all pending migrations from database/migrations.
 * Usage: php database/migrate.php [--status]
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use CiInbox\Core\MigrationRunner;
use CiInbox\Modules\Config\ConfigService;

require_once __DIR__ . '/../src/bootstrap/database.php';
initDatabase(new ConfigService(__DIR__ . '/../'));

$runner = new MigrationRunner(__DIR__ . '/migrations');

echo "=== CI-Inbox Database Migrations ===" . PHP_EOL . PHP_EOL;

if (in_array('--status', $argv, true)) {
    $pending = $runner->pending();
    echo count($runner->files()) . " migration(s), " . count($pending) . " pending" . PHP_EOL;
    foreach ($pending as $file) {
        echo "  - {$file}" . PHP_EOL;
    }
    exit(0);
}

try {
    $ran = $runner->run();
} catch (Throwable $e) {
    echo "❌ Migration failed: " . $e->getMessage() . PHP_EOL;
    exit(1);
}

if ($ran === []) {
    echo "Nothing to migrate, database is up to date." . PHP_EOL;
    exit(0);
}

foreach ($ran as $file) {
    echo "✅ {$file}" . PHP_EOL;
}
echo PHP_EOL . count($ran) . " migration(s) applied." . PHP_EOL;
