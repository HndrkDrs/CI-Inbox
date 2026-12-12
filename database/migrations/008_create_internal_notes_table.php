<?php

/**
 * Migration: Create internal_notes table
 *
 * Restored: this file had been overwritten with the content of
 * 011_add_position_to_internal_notes.php, so fresh installs never
 * created the table (018 then failed).
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;

return new class {
    public function up(): void
    {
        if (Capsule::schema()->hasTable('internal_notes')) {
            return; // table already exists
        }

        Capsule::schema()->create('internal_notes', function ($table) {
            $table->id();
            $table->foreignId('thread_id')->constrained('threads')->onDelete('cascade');
            $table->foreignId('user_id')->nullable()->constrained('users')->onDelete('set null');
            $table->text('content');
            $table->enum('type', ['user', 'system'])->default('user');
            $table->timestamps();

            $table->index('thread_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('internal_notes');
    }
};
