<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\Email;
use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Models\Thread;
use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Who may see which team mailbox.
 *
 * Rules:
 * - Admins see every mailbox.
 * - A team mailbox without assigned users is visible to every user
 *   (single-mailbox installations need no configuration).
 * - Otherwise only the assigned users see it.
 * - Threads without a mailbox (e.g. created by hand) are visible to all.
 */
class MailboxAccess
{
    /** @var array<int, int[]|null> user id => visible mailbox ids (null = all) */
    private array $cache = [];

    /**
     * Team mailbox ids the user may see, or null for "all" (admins).
     *
     * @return int[]|null
     */
    public function visibleMailboxIds(int $userId, string $role): ?array
    {
        if ($role === 'admin') {
            return null;
        }
        if (array_key_exists($userId, $this->cache)) {
            return $this->cache[$userId];
        }

        $assigned = Capsule::table('imap_account_user')
            ->select('imap_account_id')
            ->distinct()
            ->pluck('imap_account_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $mine = Capsule::table('imap_account_user')
            ->where('user_id', $userId)
            ->pluck('imap_account_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = ImapAccount::where('is_shared', true)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => !in_array($id, $assigned, true) || in_array($id, $mine, true))
            ->values()
            ->all();

        return $this->cache[$userId] = $ids;
    }

    public function canSeeMailbox(int $userId, string $role, ?int $mailboxId): bool
    {
        if ($mailboxId === null) {
            return true;
        }
        $visible = $this->visibleMailboxIds($userId, $role);

        return $visible === null || in_array($mailboxId, $visible, true);
    }

    public function canSeeThread(int $userId, string $role, int $threadId): bool
    {
        $thread = Thread::find($threadId);
        if ($thread === null) {
            return true; // the controller answers 404
        }

        return $this->canSeeMailbox($userId, $role, $thread->imap_account_id !== null ? (int) $thread->imap_account_id : null);
    }

    public function canSeeEmail(int $userId, string $role, int $emailId): bool
    {
        $threadId = Email::where('id', $emailId)->value('thread_id');

        return $threadId === null || $this->canSeeThread($userId, $role, (int) $threadId);
    }

    /**
     * Restrict a thread query to the visible mailboxes.
     *
     * @param \Illuminate\Database\Eloquent\Builder<Thread>|\Illuminate\Database\Query\Builder $query
     */
    public function scopeThreads($query, int $userId, string $role, string $column = 'imap_account_id'): void
    {
        $visible = $this->visibleMailboxIds($userId, $role);
        if ($visible === null) {
            return;
        }
        $query->where(function ($q) use ($visible, $column) {
            $q->whereNull($column);
            if ($visible !== []) {
                $q->orWhereIn($column, $visible);
            }
        });
    }
}
