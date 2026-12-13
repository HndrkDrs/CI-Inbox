<?php

/**
 * Migration 027: imap_accounts.last_error + sync_count
 *
 * ImapAccountRepository::updateLastSync() writes both columns (sync
 * status shown in the admin area), but they never existed, so every
 * finished sync failed with "Unknown column". Idempotent.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasColumn('imap_accounts', 'last_error')) {
            $schema->table('imap_accounts', function (Blueprint $table) {
                $table->text('last_error')->nullable()->after('last_sync_at');
            });
        }

        if (!$schema->hasColumn('imap_accounts', 'sync_count')) {
            $schema->table('imap_accounts', function (Blueprint $table) {
                $table->unsignedInteger('sync_count')->default(0)->after('last_error');
            });
        }
    }
};
