<?php

/**
 * Migration 026: users.role 'agent' -> 'user'
 *
 * The schema allowed ('admin', 'agent') while the whole application (user
 * management, OAuth sign-up, validation) uses 'user'. On MySQL in strict
 * mode creating a non-admin user therefore failed with "Data truncated for
 * column 'role'". Idempotent.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;

return new class {
    public function up(): void
    {
        if (Capsule::connection()->getDriverName() !== 'mysql') {
            return; // MySQL/MariaDB-specific column change
        }
        $column = Capsule::connection()->selectOne("SHOW COLUMNS FROM users LIKE 'role'");
        if (!$column || !str_contains((string) $column->Type, "'agent'")) {
            return; // already ('admin','user')
        }

        $db = Capsule::connection();
        $db->statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'agent', 'user') NOT NULL DEFAULT 'user'");
        $db->statement("UPDATE users SET role = 'user' WHERE role = 'agent' OR role = ''");
        $db->statement("ALTER TABLE users MODIFY COLUMN role ENUM('admin', 'user') NOT NULL DEFAULT 'user'");
    }
};
