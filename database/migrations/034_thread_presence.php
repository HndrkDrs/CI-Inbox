<?php

/**
 * Migration 034: who has a conversation open or is writing a reply
 *
 * Short-lived rows, refreshed every few seconds by the browser (no
 * websockets on shared hosting). Old rows are removed on the fly.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable('thread_presence')) {
            $schema->create('thread_presence', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('thread_id');
                $t->unsignedInteger('user_id');
                $t->string('state', 16); // viewing | composing
                $t->timestamp('updated_at')->nullable()->index();
                $t->unique(['thread_id', 'user_id']);
            });
        }
    }
};
