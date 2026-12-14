<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\Thread;
use CiInbox\App\Models\User;
use CiInbox\App\Repositories\SystemSettingRepositoryInterface;
use Carbon\Carbon;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Log\LoggerInterface;

/**
 * Jobs the webcron runs once per hour:
 *
 * - Reminder: conversations waiting for our reply for X days (one push per
 *   person and run, listing how many are waiting; each waiting period of a
 *   thread is reported once).
 * - Auto-archive: closed conversations move to the archive after X days.
 * - Retention (DSGVO): archived conversations whose last message is older
 *   than X months are deleted with mails, notes and attachments.
 *
 * Settings (system_settings, 0 = off):
 *   housekeeping.reminder_days        default 3
 *   housekeeping.archive_after_days   default 14
 *   housekeeping.delete_after_months  default 0 (keep forever)
 */
class HousekeepingService
{
    public const DEFAULTS = [
        'reminder_days' => 3,
        'archive_after_days' => 14,
        'delete_after_months' => 0,
    ];

    private const LIMITS = [
        'reminder_days' => 365,
        'archive_after_days' => 3650,
        'delete_after_months' => 240,
    ];

    /** Threads per run and job, keeps a webcron call short on shared hosting */
    private const BATCH = 200;

    public function __construct(
        private SystemSettingRepositoryInterface $settings,
        private PushSenderInterface $push,
        private LoggerInterface $logger
    ) {
    }

    /**
     * @return array{reminder_days: int, archive_after_days: int, delete_after_months: int}
     */
    public function settings(): array
    {
        $result = [];
        foreach (self::DEFAULTS as $key => $default) {
            $result[$key] = max(0, (int) $this->settings->getValue('housekeeping.' . $key, $default));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $values
     * @return array{reminder_days: int, archive_after_days: int, delete_after_months: int}
     * @throws \InvalidArgumentException
     */
    public function saveSettings(array $values): array
    {
        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $value = filter_var($values[$key], FILTER_VALIDATE_INT);
            if ($value === false || $value < 0 || $value > self::LIMITS[$key]) {
                throw new \InvalidArgumentException("Ungültiger Wert für {$key} (0 bis " . self::LIMITS[$key] . ').');
            }
            $this->settings->set('housekeeping.' . $key, (string) $value, false, 'integer');
        }

        return $this->settings();
    }

    /**
     * All three jobs; one failing does not stop the others.
     *
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $result = [];
        foreach (['reminders' => 'sendReminders', 'archived' => 'archiveClosed', 'deleted' => 'deleteExpired'] as $key => $job) {
            try {
                $result[$key] = $this->{$job}();
            } catch (\Throwable $e) {
                $this->logger->error("Housekeeping {$job} failed", ['error' => $e->getMessage()]);
                $result[$key] = ['error' => $e->getMessage()];
            }
        }

        return $result;
    }

    /**
     * @return int threads reported
     */
    public function sendReminders(?Carbon $now = null): int
    {
        $days = $this->settings()['reminder_days'];
        if ($days === 0) {
            return 0;
        }
        $now ??= Carbon::now();

        $threads = Thread::with('assignedUsers:users.id')
            ->whereIn('status', ['open', 'assigned'])
            ->whereNotNull('awaiting_reply_since')
            ->where('awaiting_reply_since', '<=', $now->copy()->subDays($days))
            ->where(fn ($q) => $q->whereNull('reminded_at')->orWhereColumn('reminded_at', '<', 'awaiting_reply_since'))
            ->limit(self::BATCH)
            ->get();
        if ($threads->isEmpty()) {
            return 0;
        }

        $access = new MailboxAccess();
        $users = User::where('is_active', true)->get(['id', 'role']);
        $perUser = [];
        foreach ($threads as $thread) {
            $recipients = $thread->assignedUsers->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($recipients === []) {
                $mailboxId = $thread->imap_account_id !== null ? (int) $thread->imap_account_id : null;
                $recipients = $users
                    ->filter(fn (User $u) => $access->canSeeMailbox((int) $u->id, (string) $u->role, $mailboxId))
                    ->pluck('id')->map(fn ($id) => (int) $id)->all();
            }
            foreach ($recipients as $userId) {
                $perUser[$userId][] = $thread;
            }
        }

        foreach ($perUser as $userId => $list) {
            $count = count($list);
            $this->push->queue([$userId], [
                'title' => $count === 1
                    ? sprintf('Seit %d %s unbeantwortet', $days, $days === 1 ? 'Tag' : 'Tagen')
                    : sprintf('%d Anfragen seit %d %s unbeantwortet', $count, $days, $days === 1 ? 'Tag' : 'Tagen'),
                'body' => $count === 1
                    ? ((string) $list[0]->subject ?: '(kein Betreff)')
                    : implode(', ', array_map(fn (Thread $t) => mb_strimwidth((string) $t->subject, 0, 40, '…'), array_slice($list, 0, 3))),
                'url' => $count === 1 ? '/inbox.php?thread=' . $list[0]->id : '/inbox.php?view=overdue',
                'tag' => 'overdue',
            ]);
        }

        Thread::whereIn('id', $threads->pluck('id'))->update(['reminded_at' => $now]);
        $this->logger->info('Unanswered reminders queued', ['threads' => $threads->count(), 'users' => count($perUser)]);

        return $threads->count();
    }

    /**
     * @return int threads archived
     */
    public function archiveClosed(?Carbon $now = null): int
    {
        $days = $this->settings()['archive_after_days'];
        if ($days === 0) {
            return 0;
        }
        $cutoff = ($now ?? Carbon::now())->copy()->subDays($days);

        $threads = Thread::query()
            ->where('status', 'closed')
            ->where(fn ($q) => $q->where('closed_at', '<=', $cutoff)
                ->orWhere(fn ($q) => $q->whereNull('closed_at')->where('updated_at', '<=', $cutoff)))
            ->limit(self::BATCH)
            ->get();

        foreach ($threads as $thread) {
            /** @var Thread $thread */
            $thread->status = 'archived';
            $thread->save();
        }
        if ($threads->isNotEmpty()) {
            $this->logger->info('Closed threads archived', ['count' => $threads->count(), 'after_days' => $days]);
        }

        return $threads->count();
    }

    /**
     * Delete archived conversations (DSGVO retention). Attachment files of
     * deleted mails are removed by the hourly orphan cleanup.
     *
     * @return int threads deleted
     */
    public function deleteExpired(?Carbon $now = null): int
    {
        $months = $this->settings()['delete_after_months'];
        if ($months === 0) {
            return 0;
        }
        $cutoff = ($now ?? Carbon::now())->copy()->subMonths($months);

        $ids = Thread::query()
            ->where('status', 'archived')
            ->where('last_message_at', '<=', $cutoff)
            ->limit(self::BATCH)
            ->pluck('id')
            ->all();
        if ($ids === []) {
            return 0;
        }

        // Explicit deletes: SQLite and some MySQL setups do not cascade
        Capsule::connection()->transaction(function () use ($ids) {
            foreach (['emails', 'internal_notes', 'thread_assignments', 'thread_labels'] as $table) {
                Capsule::table($table)->whereIn('thread_id', $ids)->delete();
            }
            Capsule::table('threads')->whereIn('id', $ids)->delete();
        });
        $this->logger->info('Expired conversations deleted (retention)', ['count' => count($ids), 'after_months' => $months]);

        return count($ids);
    }
}
