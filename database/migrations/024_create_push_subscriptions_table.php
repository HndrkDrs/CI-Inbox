<?php

/**
 * Migration: Create push_subscriptions table
 *
 * One row per browser/device a user enabled Web Push notifications on.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;

return new class {
    public function up(): void
    {
        if (Capsule::schema()->hasTable('push_subscriptions')) {
            return;
        }

        Capsule::schema()->create('push_subscriptions', function ($table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->text('endpoint');
            $table->char('endpoint_hash', 64)->unique(); // sha256(endpoint), TEXT can't be unique in MySQL
            $table->string('public_key', 255);  // p256dh
            $table->string('auth_token', 255);  // auth
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('push_subscriptions');
    }
};
