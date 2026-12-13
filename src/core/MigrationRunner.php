<?php

declare(strict_types=1);

namespace CiInbox\Core;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;

/**
 * Runs the files in database/migrations in filename order.
 *
 * Used by the CLI (database/migrate.php) and the setup wizard, so both
 * install the same schema. Applied migrations are recorded in a
 * Laravel-compatible `migrations` table (id, migration, batch) and are not
 * run again.
 *
 * Migration files come in three styles, all supported:
 * - `return new class { public function up(): void {...} };`
 * - `return function () {...};`
 * - plain scripts that do their work when included
 *
 * All migrations are written to be idempotent (hasTable/hasColumn checks),
 * so installations from before the `migrations` table existed simply run
 * everything once and are then tracked.
 */
final class MigrationRunner
{
    private const TABLE = 'migrations';

    public function __construct(
        private readonly string $migrationsPath,
        private readonly ?Connection $connection = null
    ) {
    }

    /**
     * Run all pending migrations.
     *
     * @return string[] Filenames that were run, in order
     * @throws \Throwable When a migration fails; earlier ones stay recorded
     */
    public function run(): array
    {
        $db = $this->db();
        $this->ensureTable();

        $pending = $this->pending();
        if ($pending === []) {
            return [];
        }

        $batch = (int) $db->table(self::TABLE)->max('batch') + 1;
        $isMysql = $db->getDriverName() === 'mysql';

        // Foreign keys may reference tables created by later migrations
        if ($isMysql) {
            $db->statement('SET FOREIGN_KEY_CHECKS=0');
        }

        $ran = [];
        try {
            foreach ($pending as $file) {
                $this->runFile($this->migrationsPath . '/' . $file);
                $db->table(self::TABLE)->insert(['migration' => $file, 'batch' => $batch]);
                $ran[] = $file;
            }
        } finally {
            if ($isMysql) {
                $db->statement('SET FOREIGN_KEY_CHECKS=1');
            }
        }

        return $ran;
    }

    /**
     * @return string[] Migration filenames not yet recorded as applied
     */
    public function pending(): array
    {
        $applied = $this->db()->getSchemaBuilder()->hasTable(self::TABLE)
            ? $this->db()->table(self::TABLE)->pluck('migration')->all()
            : [];

        return array_values(array_diff($this->files(), $applied));
    }

    /**
     * @return string[] All migration filenames, sorted
     */
    public function files(): array
    {
        $files = array_map('basename', glob($this->migrationsPath . '/*.php') ?: []);
        sort($files, SORT_STRING);
        return $files;
    }

    private function runFile(string $path): void
    {
        // Older migrations echo progress; keep that out of web responses
        ob_start();
        try {
            $migration = (static fn (string $__file) => require $__file)($path);

            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            } elseif (is_callable($migration)) {
                $migration();
            }
        } finally {
            ob_end_clean();
        }
    }

    private function ensureTable(): void
    {
        $schema = $this->db()->getSchemaBuilder();
        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $schema->create(self::TABLE, function ($table) {
            $table->increments('id');
            $table->string('migration', 255);
            $table->integer('batch');
        });
    }

    private function db(): Connection
    {
        return $this->connection ?? Capsule::connection();
    }
}
