<?php

namespace CiInbox\App\Models;

/**
 * Thread Model
 * 
 * Represents an email conversation thread.
 */
class Thread extends BaseModel
{
    protected $table = 'threads';

    protected $fillable = [
        'imap_account_id',
        'subject',
        'sender_name',
        'sender_email',
        'participants',
        'preview',
        'status',
        'last_message_at',
        'message_count',
        'has_attachments',
    ];

    protected $casts = [
        'participants' => 'array',
        'has_attachments' => 'boolean',
        'last_message_at' => 'datetime',
        'message_count' => 'integer',
        'imap_account_id' => 'integer',
        'closed_at' => 'datetime',
        'reminded_at' => 'datetime',
        'awaiting_reply_since' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * closed_at follows the status, whoever changes it (single edit, bulk,
     * status service). Auto-archive counts from there. Closing also ends
     * "waiting for our reply".
     */
    protected static function booted(): void
    {
        static::saving(function (Thread $thread) {
            if (!$thread->isDirty('status')) {
                return;
            }
            $done = in_array($thread->status, ['closed', 'archived'], true);
            if ($done && $thread->awaiting_reply_since !== null) {
                $thread->awaiting_reply_since = null; // done, nothing to answer
            }
            if ($thread->status === 'closed') {
                $thread->closed_at = \Carbon\Carbon::now();
            } elseif (!$done && $thread->closed_at !== null) {
                $thread->closed_at = null; // reopened
            }
        });
    }

    /**
     * Team mailbox this conversation belongs to
     */
    public function mailbox()
    {
        return $this->belongsTo(ImapAccount::class, 'imap_account_id');
    }

    /**
     * Get emails in this thread
     */
    public function emails()
    {
        return $this->hasMany(Email::class)->orderBy('sent_at');
    }

    /**
     * Get assigned users
     */
    public function assignedUsers()
    {
        return $this->belongsToMany(User::class, 'thread_assignments')
            ->withPivot('assigned_at');
    }

    /**
     * Get labels applied to this thread
     */
    public function labels()
    {
        return $this->belongsToMany(Label::class, 'thread_labels')
            ->withPivot('applied_at');
    }

    /**
     * Get internal notes for this thread
     */
    public function notes()
    {
        return $this->hasMany(InternalNote::class)->orderBy('created_at', 'desc');
    }

    /**
     * Check if all emails in thread are read
     * This is a computed property based on email is_read status
     */
    public function getIsReadAttribute(): bool
    {
        // If emails not loaded, load them
        if (!$this->relationLoaded('emails')) {
            $this->load('emails');
        }

        // If no emails, consider it read
        if ($this->emails->isEmpty()) {
            return true;
        }

        // Thread is read if ALL emails are read
        return $this->emails->every(fn($email) => $email->is_read);
    }
}
