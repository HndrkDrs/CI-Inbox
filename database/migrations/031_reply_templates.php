<?php

/**
 * Migration 031: text templates (Textbausteine)
 *
 * user_id null = team template (everyone can use and edit it),
 * otherwise a personal template of that user.
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable('reply_templates')) {
            $schema->create('reply_templates', function (Blueprint $t) {
                $t->increments('id');
                $t->unsignedInteger('user_id')->nullable()->index();
                $t->string('title', 120);
                $t->text('body');
                $t->unsignedInteger('created_by')->nullable();
                $t->unsignedInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }
    }
};
