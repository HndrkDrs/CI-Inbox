<?php

/**
 * Migration 028: imap_accounts.is_shared, inbox_folder, validate_cert
 *
 * Until now every active IMAP account was imported into the shared team
 * inbox, including the personal accounts users add for "take over a
 * conversation" (and the admin's optional personal account from the setup
 * wizard). Only accounts with is_shared = 1 are imported from now on.
 *
 * Existing installations: the account that matches the old Admin > IMAP
 * settings (system_settings imap.host + imap.username) becomes the shared
 * one; otherwise the oldest active account whose address differs from its
 * owner's login address (the wizard's team mailbox); otherwise the oldest
 * account. The plaintext imap.password setting is removed. Idempotent.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();
        $db = Capsule::connection();

        if (!$schema->hasColumn('imap_accounts', 'is_shared')) {
            $schema->table('imap_accounts', function (Blueprint $table) {
                $table->boolean('is_shared')->default(false)->after('is_default');
            });
        }
        if (!$schema->hasColumn('imap_accounts', 'inbox_folder')) {
            $schema->table('imap_accounts', function (Blueprint $table) {
                $table->string('inbox_folder', 255)->default('INBOX')->after('imap_encryption');
            });
        }
        if (!$schema->hasColumn('imap_accounts', 'validate_cert')) {
            $schema->table('imap_accounts', function (Blueprint $table) {
                $table->boolean('validate_cert')->default(true)->after('inbox_folder');
            });
        }

        if ($db->table('imap_accounts')->where('is_shared', true)->exists()) {
            return;
        }

        $sharedId = null;
        $hasSettings = $schema->hasTable('system_settings');

        if ($hasSettings) {
            $settings = $db->table('system_settings')
                ->whereIn('setting_key', ['imap.host', 'imap.username'])
                ->pluck('setting_value', 'setting_key');
            if (!empty($settings['imap.host']) && !empty($settings['imap.username'])) {
                $sharedId = $db->table('imap_accounts')
                    ->where('imap_host', $settings['imap.host'])
                    ->where('imap_username', $settings['imap.username'])
                    ->orderBy('id')
                    ->value('id');
            }
        }

        if ($sharedId === null) {
            $sharedId = $db->table('imap_accounts as a')
                ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->where('a.is_active', true)
                ->where(function ($q) {
                    $q->whereNull('u.email')->orWhereColumn('a.email', '!=', 'u.email');
                })
                ->orderBy('a.id')
                ->value('a.id');
        }

        if ($sharedId === null) {
            $sharedId = $db->table('imap_accounts')->orderBy('id')->value('id');
        }

        if ($sharedId !== null) {
            $db->table('imap_accounts')->where('id', $sharedId)->update(['is_shared' => true]);
        }

        if ($hasSettings) {
            $db->table('system_settings')->where('setting_key', 'imap.password')->delete();
        }
    }
};
