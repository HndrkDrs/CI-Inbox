<?php

/**
 * Migration: labels.display_order
 *
 * Label model, repository and API sort by display_order, but no migration
 * ever created the column, so loading labels failed with "Unknown column".
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable('labels') || $schema->hasColumn('labels', 'display_order')) {
            return;
        }

        $schema->table('labels', function ($table) {
            $table->integer('display_order')->default(0);
        });
    }

    public function down(): void
    {
        if (Capsule::schema()->hasColumn('labels', 'display_order')) {
            Capsule::schema()->table('labels', function ($table) {
                $table->dropColumn('display_order');
            });
        }
    }
};
