<?php

/**
 * Migration: Update thread status enum
 * 
 * Add 'assigned' status for workflow automation.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

// Idempotent: only run once. Re-running would turn every legitimately
// 'pending' thread into 'assigned'.
if (Capsule::connection()->getDriverName() !== 'mysql') {
    return; // MySQL/MariaDB-specific column change; new installations already have it
}

$column = Capsule::selectOne("SHOW COLUMNS FROM threads LIKE 'status'");
if ($column && str_contains((string) $column->Type, "'assigned'")) {
    return;
}

// MySQL: Modify ENUM directly - keep 'archived' from migration 012
Capsule::statement("
    ALTER TABLE threads 
    MODIFY COLUMN status ENUM('open', 'assigned', 'pending', 'closed', 'archived') 
    DEFAULT 'open'
");

// Update 'pending' status to 'assigned' for consistency
Capsule::statement("
    UPDATE threads 
    SET status = 'assigned' 
    WHERE status = 'pending'
");
