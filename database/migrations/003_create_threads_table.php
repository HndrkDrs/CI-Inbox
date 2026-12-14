<?php

/**
 * Migration: Create threads table
 * 
 * Stores email conversation threads.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

// Never drop existing tables: re-running migrations must not destroy data.
if (Capsule::schema()->hasTable('threads')) {
    return;
}

Capsule::schema()->create('threads', function ($table) {
    $table->id();
    $table->string('subject', 500);
    $table->json('participants'); // Array of email addresses
    $table->text('preview')->nullable(); // First 200 chars of latest email
    // Full list for new installations; 012/015 extend older ones
    $table->enum('status', ['open', 'assigned', 'pending', 'closed', 'archived'])->default('open');
    $table->timestamp('last_message_at');
    $table->integer('message_count')->default(0);
    $table->boolean('has_attachments')->default(false);
    $table->timestamps();
    
    $table->index('status');
    $table->index('last_message_at');
    if (Capsule::connection()->getDriverName() === 'mysql') {
        $table->fullText('subject'); // For search (MySQL/MariaDB only)
    }
});
