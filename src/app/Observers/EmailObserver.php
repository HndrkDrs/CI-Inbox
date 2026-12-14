<?php

namespace CiInbox\App\Observers;

use CiInbox\App\Models\Email;
use CiInbox\App\Models\Thread;
use CiInbox\App\Services\NotificationService;
use CiInbox\App\Services\ThreadStatusService;
use CiInbox\Core\Container;

/**
 * Email Observer
 * 
 * Listens to Email model events and triggers status updates.
 */
class EmailObserver
{
    private ThreadStatusService $statusService;

    public function __construct()
    {
        $this->statusService = Container::getInstance()->get(ThreadStatusService::class);
    }

    /**
     * Handle the Email "created" event.
     */
    public function created(Email $email): void
    {
        // "Waiting for our reply" since the first unanswered incoming mail;
        // our own reply clears it (reminders and the overdue marker use it)
        if (($email->direction ?? 'incoming') === 'outgoing') {
            Thread::where('id', $email->thread_id)->update(['awaiting_reply_since' => null]);
        } else {
            Thread::where('id', $email->thread_id)->whereNull('awaiting_reply_since')
                ->update(['awaiting_reply_since' => $email->sent_at ?? \Carbon\Carbon::now()]);
        }

        // Update thread status when new email arrives
        $thread = Thread::find($email->thread_id);
        
        if ($thread) {
            $this->statusService->updateStatusOnNewEmail($thread, $email);
        }

        // Push notification; must never break mail sync
        try {
            Container::getInstance()->get(NotificationService::class)->onIncomingEmail($email);
        } catch (\Throwable $e) {
            error_log('Push notification for new email failed: ' . $e->getMessage());
        }
    }
}
