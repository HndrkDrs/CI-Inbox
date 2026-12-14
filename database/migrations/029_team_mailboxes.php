<?php

/**
 * Migration 029: several team mailboxes, user assignment, OAuth2
 *
 * - imap_accounts: display name, optional own SMTP server per mailbox,
 *   OAuth2 sign-in (Microsoft 365 / Google) instead of a password
 * - imap_account_user: which users see which team mailbox. A mailbox
 *   without any assigned user is visible to every user (so existing
 *   single-mailbox installations keep working unchanged). Admins see all.
 * - threads.imap_account_id: the team mailbox a conversation belongs to,
 *   back-filled from the thread's e-mails.
 *
 * Idempotent.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();
        $db = Capsule::connection();

        $columns = [
            'name' => fn (Blueprint $t) => $t->string('name', 100)->nullable(),
            'smtp_host' => fn (Blueprint $t) => $t->string('smtp_host', 255)->nullable(),
            'smtp_port' => fn (Blueprint $t) => $t->integer('smtp_port')->nullable(),
            'smtp_encryption' => fn (Blueprint $t) => $t->string('smtp_encryption', 10)->nullable(),
            'smtp_username' => fn (Blueprint $t) => $t->string('smtp_username', 255)->nullable(),
            'smtp_password_encrypted' => fn (Blueprint $t) => $t->text('smtp_password_encrypted')->nullable(),
            'auth_type' => fn (Blueprint $t) => $t->string('auth_type', 20)->default('password'),
            'oauth_provider' => fn (Blueprint $t) => $t->string('oauth_provider', 20)->nullable(),
            'oauth_refresh_token_encrypted' => fn (Blueprint $t) => $t->text('oauth_refresh_token_encrypted')->nullable(),
            'oauth_access_token_encrypted' => fn (Blueprint $t) => $t->text('oauth_access_token_encrypted')->nullable(),
            'oauth_expires_at' => fn (Blueprint $t) => $t->timestamp('oauth_expires_at')->nullable(),
        ];
        foreach ($columns as $name => $add) {
            if (!$schema->hasColumn('imap_accounts', $name)) {
                $schema->table('imap_accounts', function (Blueprint $t) use ($add) {
                    $add($t);
                });
            }
        }

        if (!$schema->hasTable('imap_account_user')) {
            $schema->create('imap_account_user', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('imap_account_id');
                $t->unsignedBigInteger('user_id');
                $t->timestamps();
                $t->unique(['imap_account_id', 'user_id']);
                $t->index('user_id');
            });
        }

        if (!$schema->hasColumn('threads', 'imap_account_id')) {
            $schema->table('threads', function (Blueprint $t) {
                $t->unsignedBigInteger('imap_account_id')->nullable()->after('id');
                $t->index('imap_account_id');
            });

            // Back-fill: the team mailbox the thread's e-mails came from
            $sharedIds = $db->table('imap_accounts')->where('is_shared', true)->pluck('id')->all();
            $pairs = $db->table('emails')
                ->whereIn('imap_account_id', $sharedIds ?: [0])
                ->selectRaw('thread_id, MIN(imap_account_id) as account_id')
                ->groupBy('thread_id')
                ->get();
            foreach ($pairs as $pair) {
                $db->table('threads')->where('id', $pair->thread_id)
                    ->update(['imap_account_id' => $pair->account_id]);
            }

            // Threads without a mailbox (manually created) go to the first
            // team mailbox, if there is one
            $shared = $db->table('imap_accounts')->where('is_shared', true)->orderBy('id')->value('id');
            if ($shared !== null) {
                $db->table('threads')->whereNull('imap_account_id')->update(['imap_account_id' => $shared]);
            }
        }
    }
};
