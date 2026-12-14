<?php

/**
 * Migration: Add 'archived' status to threads table
 * 
 * Extends the status enum to include 'archived' option.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Illuminate\Database\Capsule\Manager as Capsule;
use CiInbox\Core\Container;

// Raw SQL to modify enum
$pdo = Capsule::connection()->getPdo();

// Idempotent: skip if 'archived' is already allowed. Re-running this blindly
// would drop the 'assigned' value added by migration 015.
if (Capsule::connection()->getDriverName() !== 'mysql') {
    return; // MySQL/MariaDB-specific column change; new installations already have it
}

$column = Capsule::selectOne("SHOW COLUMNS FROM threads LIKE 'status'");
if ($column && str_contains((string) $column->Type, "'archived'")) {
    return;
}

$pdo->exec("ALTER TABLE threads MODIFY COLUMN status ENUM('open', 'pending', 'closed', 'archived') DEFAULT 'open'");

echo "✓ Added 'archived' to threads.status enum\n";
