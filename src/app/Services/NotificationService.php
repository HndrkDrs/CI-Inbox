<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\Email;
use CiInbox\App\Models\Thread;
use CiInbox\App\Models\User;
use Psr\Log\LoggerInterface;

/**
 * Decides WHO gets notified about WHAT (business rules).
 * Delivery is delegated to a PushSenderInterface.
 *
 * Rules:
 * - Incoming mail in an assigned thread  -> only the assignees.
 * - Incoming mail in an unassigned thread -> every active team member.
 * - Own outgoing mail                     -> nobody.
 * - Mail older than 24h (first sync / backlog import) -> nobody.
 * - Thread assigned to someone            -> the new assignees, not the person who assigned.
 *
 * Payloads carry sender and subject only, never mail content.
 */
class NotificationService
{
    private const MAX_AGE_SECONDS = 86400;

    public function __construct(
        private PushSenderInterface $sender,
        private LoggerInterface $logger
    ) {}

    public function onIncomingEmail(Email $email): void
    {
        if (($email->direction ?? 'incoming') === 'outgoing') {
            return;
        }

        $sentAt = $email->sent_at ? strtotime((string) $email->sent_at) : time();
        if ($sentAt !== false && $sentAt < time() - self::MAX_AGE_SECONDS) {
            return; // backlog import, don't flood phones
        }

        $thread = Thread::find($email->thread_id);
        if (!$thread) {
            return;
        }

        $recipients = $thread->assignedUsers()->pluck('users.id')->all();
        if ($recipients === []) {
            // Everyone who may see the thread's team mailbox
            $mailboxId = $thread->imap_account_id !== null ? (int) $thread->imap_account_id : null;
            $access = new MailboxAccess();
            $recipients = User::where('is_active', true)->get(['id', 'role'])
                ->filter(fn (User $u) => $access->canSeeMailbox((int) $u->id, (string) $u->role, $mailboxId))
                ->pluck('id')
                ->all();
        }

        $this->sender->queue($recipients, [
            'title' => $email->from_name ?: ($email->from_email ?: $this->t('push.new_email', 'Neue E-Mail')),
            'body' => $thread->subject ?: $this->t('push.no_subject', '(kein Betreff)'),
            'url' => '/inbox.php?thread=' . $thread->id,
            'tag' => 'thread-' . $thread->id,
        ]);
    }

    /**
     * @param int[] $newUserIds Users that were added to the thread
     */
    public function onThreadAssigned(Thread $thread, array $newUserIds, ?int $assignedByUserId): void
    {
        $recipients = array_values(array_filter(
            array_map('intval', $newUserIds),
            fn (int $id) => $id !== $assignedByUserId
        ));

        if ($recipients === []) {
            return;
        }

        $this->sender->queue($recipients, [
            'title' => $this->t('push.assigned_to_you', 'Dir zugewiesen'),
            'body' => $thread->subject ?: $this->t('push.no_subject', '(kein Betreff)'),
            'url' => '/inbox.php?thread=' . $thread->id,
            'tag' => 'thread-' . $thread->id,
        ]);

        $this->logger->info('Assignment notification queued', ['thread_id' => $thread->id, 'recipients' => $recipients]);
    }

    private function t(string $key, string $fallback): string
    {
        if (function_exists('__')) {
            $value = __($key);
            if (is_string($value) && $value !== $key) {
                return $value;
            }
        }
        return $fallback;
    }
}
