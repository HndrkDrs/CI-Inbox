<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Support;

use CiInbox\Core\MigrationRunner;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * In-memory SQLite database with the real schema (all migrations).
 * Use in setUp(): $this->migrateDatabase();
 */
trait MigratedDatabase
{
    protected function migrateDatabase(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        // Like src/bootstrap/database.php: model events (Thread::booted) need it
        $capsule->setEventDispatcher(new \Illuminate\Events\Dispatcher(new \Illuminate\Container\Container()));
        $capsule->bootEloquent();
        \Illuminate\Database\Eloquent\Model::clearBootedModels();

        ob_start(); // some migrations echo progress
        try {
            (new MigrationRunner(dirname(__DIR__, 3) . '/database/migrations'))->run();
        } finally {
            ob_end_clean();
        }
    }

    protected function makeUser(string $email, string $role = 'user'): int
    {
        return (int) Capsule::table('users')->insertGetId([
            'email' => $email,
            'name' => ucfirst(strtok($email, '@') ?: $email),
            'password_hash' => 'x',
            'role' => $role,
            'is_active' => true,
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function makeThread(string $subject, ?int $mailboxId = null, array $extra = []): \CiInbox\App\Models\Thread
    {
        return \CiInbox\App\Models\Thread::create($extra + [
            'subject' => $subject,
            'imap_account_id' => $mailboxId,
            'participants' => [],
            'status' => 'open',
            'last_message_at' => \Carbon\Carbon::now(),
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function makeMailbox(string $email, array $extra = []): int
    {
        return (int) Capsule::table('imap_accounts')->insertGetId($extra + [
            'user_id' => 1,
            'email' => $email,
            'imap_host' => 'imap.example.org',
            'imap_port' => 993,
            'imap_username' => $email,
            'imap_password_encrypted' => 'secret',
            'imap_encryption' => 'ssl',
            'is_shared' => true,
            'is_active' => true,
        ]);
    }
}
