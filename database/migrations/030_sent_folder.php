<?php

/**
 * Migration 030: save replies in the mailbox's sent folder (IMAP APPEND)
 *
 * imap_accounts.save_to_sent: on by default
 * imap_accounts.sent_folder: detected folder (null = detect on first use)
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasColumn('imap_accounts', 'save_to_sent')) {
            $schema->table('imap_accounts', function (Blueprint $t) {
                $t->boolean('save_to_sent')->default(true);
            });
        }
        if (!$schema->hasColumn('imap_accounts', 'sent_folder')) {
            $schema->table('imap_accounts', function (Blueprint $t) {
                $t->string('sent_folder', 255)->nullable();
            });
        }
    }
};
