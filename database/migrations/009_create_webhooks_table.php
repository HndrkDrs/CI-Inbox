<?php

/**
 * Migration 009: Create webhooks and webhook_deliveries tables
 *
 * Event notifications to external systems (HMAC-signed POST requests).
 *
 * Until 2026-12 this file declared a class without returning it, so the
 * migration runners never executed it and the tables were missing on every
 * installation. It is idempotent, so existing installations pick it up on
 * the next migration run.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable('webhooks')) {
            $schema->create('webhooks', function ($table) {
                $table->bigIncrements('id');
                $table->string('url', 500);
                $table->json('events'); // ['thread.created', 'email.sent']
                $table->string('secret', 255); // HMAC secret
                $table->boolean('is_active')->default(true);
                $table->timestamp('last_triggered_at')->nullable();
                $table->integer('failed_attempts')->default(0);
                $table->timestamps();

                $table->index('is_active');
            });
        }

        if (!$schema->hasTable('webhook_deliveries')) {
            $schema->create('webhook_deliveries', function ($table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('webhook_id');
                $table->string('event_type', 100);
                $table->json('payload');
                $table->integer('response_status')->nullable();
                $table->text('response_body')->nullable();
                $table->integer('attempts')->default(1);
                $table->timestamp('delivered_at')->nullable();
                $table->timestamps();

                $table->foreign('webhook_id')
                      ->references('id')
                      ->on('webhooks')
                      ->onDelete('cascade');

                $table->index('webhook_id');
                $table->index('event_type');
                $table->index('created_at');
            });
        }
    }

    public function down(): void
    {
        Capsule::schema()->dropIfExists('webhook_deliveries');
        Capsule::schema()->dropIfExists('webhooks');
    }
};
