<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Collision warning: who else has a conversation open or is writing a
 * reply right now. The browser pings every ~15 s while a thread is open;
 * an entry counts as active for ACTIVE_SECONDS after the last ping.
 */
class PresenceService
{
    public const ACTIVE_SECONDS = 45;
    public const STATES = ['viewing', 'composing'];

    /**
     * Record the user's state ('left' removes it) and return the others.
     *
     * @return array<int, array{user_id: int, name: string, state: string}>
     */
    public function ping(int $threadId, int $userId, string $state, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();

        if (in_array($state, self::STATES, true)) {
            Capsule::table('thread_presence')->updateOrInsert(
                ['thread_id' => $threadId, 'user_id' => $userId],
                ['state' => $state, 'updated_at' => $now]
            );
        } else {
            Capsule::table('thread_presence')->where(['thread_id' => $threadId, 'user_id' => $userId])->delete();
        }

        // Housekeeping on the fly: drop rows nobody refreshed for an hour
        if (random_int(1, 50) === 1) {
            Capsule::table('thread_presence')->where('updated_at', '<', $now->copy()->subHour())->delete();
        }

        return $this->others($threadId, $userId, $now);
    }

    /**
     * @return array<int, array{user_id: int, name: string, state: string}>
     */
    public function others(int $threadId, int $userId, ?Carbon $now = null): array
    {
        $since = ($now ?? Carbon::now())->copy()->subSeconds(self::ACTIVE_SECONDS);

        return Capsule::table('thread_presence as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.thread_id', $threadId)
            ->where('p.user_id', '!=', $userId)
            ->where('p.updated_at', '>=', $since)
            ->orderByRaw("CASE WHEN p.state = 'composing' THEN 0 ELSE 1 END")
            ->orderBy('u.name')
            ->get(['p.user_id', 'u.name', 'u.email', 'p.state'])
            ->map(fn ($row) => [
                'user_id' => (int) $row->user_id,
                'name' => (string) ($row->name ?: $row->email),
                'state' => (string) $row->state,
            ])
            ->all();
    }
}
