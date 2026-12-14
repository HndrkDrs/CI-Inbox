<?php

/**
 * Migration 035: blocked senders ("digitales Hausrecht")
 *
 * pattern: a full address (spam@example.com) or a domain (@example.com).
 * Mail from a blocked sender is not imported; it stays on the mail server.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable('blocked_senders')) {
            $schema->create('blocked_senders', function (Blueprint $t) {
                $t->increments('id');
                $t->string('pattern', 255)->unique();
                $t->string('reason', 255)->nullable();
                $t->unsignedInteger('created_by')->nullable();
                $t->unsignedInteger('blocked_count')->default(0);
                $t->timestamp('last_blocked_at')->nullable();
                $t->timestamps();
            });
        }
    }
};
