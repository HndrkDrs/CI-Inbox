<?php

/**
 * Migration 032: reminders and auto-archive
 *
 * threads.closed_at:   when the thread was closed (auto-archive counts from here)
 * threads.awaiting_reply_since: oldest incoming mail we have not answered yet
 *                               (null = answered or nothing to answer)
 * threads.reminded_at: last "unanswered" reminder (one per waiting period)
 */

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;

return new class {
    public function up(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasColumn('threads', 'closed_at')) {
            $schema->table('threads', function (Blueprint $t) {
                $t->timestamp('closed_at')->nullable();
            });
            // Threads closed before this update: count from their last change
            Capsule::table('threads')->where('status', 'closed')->update([
                'closed_at' => Capsule::raw('updated_at'),
            ]);
        }
        if (!$schema->hasColumn('threads', 'awaiting_reply_since')) {
            $schema->table('threads', function (Blueprint $t) {
                $t->timestamp('awaiting_reply_since')->nullable()->index();
            });
            // Back-fill: incoming mails after our last outgoing one
            $lastOut = Capsule::table('emails')->where('direction', 'outgoing')
                ->groupBy('thread_id')->selectRaw('thread_id, MAX(sent_at) AS last_out')
                ->pluck('last_out', 'thread_id');
            Capsule::table('emails')->where('direction', 'incoming')
                ->groupBy('thread_id')->selectRaw('thread_id, MIN(sent_at) AS first_in, MAX(sent_at) AS last_in')
                ->get()
                ->each(function ($row) use ($lastOut) {
                    $out = $lastOut[$row->thread_id] ?? null;
                    if ($out !== null && $out >= $row->last_in) {
                        return; // answered
                    }
                    $since = $out === null ? $row->first_in : Capsule::table('emails')
                        ->where('thread_id', $row->thread_id)->where('direction', 'incoming')
                        ->where('sent_at', '>', $out)->min('sent_at');
                    Capsule::table('threads')->where('id', $row->thread_id)->update(['awaiting_reply_since' => $since]);
                });
        }
        if (!$schema->hasColumn('threads', 'reminded_at')) {
            $schema->table('threads', function (Blueprint $t) {
                $t->timestamp('reminded_at')->nullable();
            });
        }
    }
};
