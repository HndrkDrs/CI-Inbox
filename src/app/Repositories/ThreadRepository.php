<?php

namespace CiInbox\App\Repositories;

use CiInbox\App\Models\Thread;
use CiInbox\Modules\Logger\LoggerService;
use Illuminate\Support\Collection;

/**
 * Thread Repository
 * 
 * Database operations for Thread model.
 * Implements ThreadRepositoryInterface for unified API access.
 */
class ThreadRepository implements ThreadRepositoryInterface
{
    public function __construct(
        private LoggerService $logger
    ) {}
    
    /**
     * Find thread by ID
     * 
     * @param int $id
     * @return Thread|null
     */
    public function find(int $id): ?Thread
    {
        try {
            $thread = Thread::with(['emails', 'assignedUsers'])->find($id);
            
            if ($thread) {
                $this->logger->debug('ThreadRepository: Thread found', ['thread_id' => $id]);
            } else {
                $this->logger->debug('ThreadRepository: Thread not found', ['thread_id' => $id]);
            }
            
            return $thread;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to find thread', [
                'thread_id' => $id,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Find thread by ID (Interface method)
     * Alias for find()
     */
    public function findById(int $id): ?Thread
    {
        return $this->find($id);
    }
    
    /**
     * Find thread by thread UID
     */
    public function findByThreadUid(string $threadUid): ?Thread
    {
        try {
            $thread = Thread::where('thread_uid', $threadUid)->first();
            
            if ($thread) {
                $this->logger->debug('ThreadRepository: Thread found by UID', ['thread_uid' => $threadUid]);
            }
            
            return $thread;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to find thread by UID', [
                'thread_uid' => $threadUid,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Find thread by subject and time window
     * 
     * @param string $subject
     * @param \DateTime $date
     * @param int $windowDays
     * @return int|null Thread ID
     */
    public function findBySubjectAndTimeWindow(string $subject, \DateTime $date, int $windowDays = 30, ?int $mailboxId = null): ?int
    {
        try {
            $normalized = $this->normalizeSubject($subject);
            if ($normalized === '' || mb_strlen($normalized) < 4) {
                return null; // too generic to group by
            }
            $timeWindow = (clone $date)->modify("-{$windowDays} days");

            // LIKE narrows the candidates, the exact comparison decides
            // ("Test" must not match "Test 2").
            $like = '%' . addcslashes($normalized, '%_\\') . '%';
            $thread = Thread::where('subject', 'LIKE', $like)
                ->where('last_message_at', '>=', $timeWindow)
                // same team mailbox only: info@ and kasse@ stay apart
                ->when($mailboxId !== null, fn ($q) => $q->where('imap_account_id', $mailboxId))
                ->orderByDesc('last_message_at')
                ->limit(20)
                ->get()
                ->first(fn (Thread $t) => mb_strtolower($this->normalizeSubject((string) $t->subject)) === mb_strtolower($normalized));

            if ($thread) {
                $this->logger->debug('ThreadRepository: Found thread by subject', [
                    'thread_id' => $thread->id,
                    'subject' => $subject
                ]);
            }
            
            return $thread?->id;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to find thread by subject', [
                'subject' => $subject,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Create new thread
     * 
     * @param array $data
     * @return Thread
     */
    public function create(array $data): Thread
    {
        try {
            $thread = Thread::create($data);
            
            $this->logger->info('ThreadRepository: Thread created', [
                'thread_id' => $thread->id,
                'subject' => $thread->subject
            ]);
            
            return $thread;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to create thread', [
                'data' => $data,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Update thread
     * 
     * @param Thread $thread
     * @param array $data
     * @return Thread
     */
    public function update(Thread $thread, array $data): Thread
    {
        try {
            $thread->update($data);
            
            $this->logger->info('ThreadRepository: Thread updated', [
                'thread_id' => $thread->id,
                'changes' => array_keys($data)
            ]);
            
            return $thread;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to update thread', [
                'thread_id' => $thread->id,
                'data' => $data,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Find all threads (Interface method)
     * 
     * @param array $filters
     * @return Collection
     */
    public function findAll(array $filters = []): Collection
    {
        $limit = $filters['limit'] ?? 100;
        return $this->getAll($filters, $limit);
    }
    
    /**
     * Get all threads
     * 
     * @param array $filters
     * @param int $limit
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getAll(array $filters = [], int $limit = 100)
    {
        try {
            // Load with relations for full detail view
            $query = Thread::with(['emails', 'labels', 'assignedUsers']);
            
            // Team mailboxes: only the ones the user may see (null = all)
            if (array_key_exists('mailbox_ids', $filters) && $filters['mailbox_ids'] !== null) {
                $visible = $filters['mailbox_ids'];
                $query->where(function ($q) use ($visible) {
                    $q->whereNull('imap_account_id');
                    if ($visible !== []) {
                        $q->orWhereIn('imap_account_id', $visible);
                    }
                });
            }
            if (!empty($filters['mailbox'])) {
                $query->where('imap_account_id', (int) $filters['mailbox']);
            }

            // Apply filters
            if (isset($filters['status'])) {
                $query->where('status', $filters['status']);
            }
            
            if (isset($filters['assigned_user_id'])) {
                $query->whereHas('assignments', function($q) use ($filters) {
                    $q->where('user_id', $filters['assigned_user_id']);
                });
            }
            
            if (isset($filters['label'])) {
                $query->whereHas('labels', function($q) use ($filters) {
                    $q->where('labels.id', $filters['label']);
                });
            }
            
            // Full-text search: subject, sender, mail texts and internal notes
            if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
                $this->applySearch($query, trim((string) $filters['search']), $this->useFullText);
            }

            try {
                $threads = (clone $query)->orderBy('last_message_at', 'desc')->limit($limit)->get();
            } catch (\Illuminate\Database\QueryException $e) {
                if (!$this->useFullText || stripos($e->getMessage(), 'FULLTEXT') === false) {
                    throw $e;
                }
                // Hosting DB without the FULLTEXT index: search with LIKE
                $this->logger->warning('FULLTEXT index missing, search falls back to LIKE');
                $this->useFullText = false;
                return $this->getAll($filters, $limit);
            }

            
            $this->logger->debug('ThreadRepository: Fetched threads', [
                'count' => $threads->count(),
                'filters' => $filters,
                'limit' => $limit
            ]);
            
            return $threads;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to fetch threads', [
                'filters' => $filters,
                'limit' => $limit,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /** MATCH ... AGAINST on emails(subject, body_plain); off for SQLite or a missing index */
    private bool $useFullText = true;

    /**
     * Restrict $query to threads matching $term in the subject, sender,
     * any mail (subject, text, sender) or a user's internal note.
     * MySQL/MariaDB use the FULLTEXT index for mail texts (all words, as
     * prefixes); other databases and short words use LIKE.
     */
    private function applySearch($query, string $term, bool $fullText): void
    {
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $words = array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $w) => mb_strlen($w) >= 3
        );
        $fullText = $fullText && $words !== []
            && \Illuminate\Database\Capsule\Manager::connection()->getDriverName() === 'mysql';
        $against = implode(' ', array_map(fn (string $w) => '+' . $w . '*', $words));

        $query->where(function ($q) use ($like, $fullText, $against) {
            $q->where('subject', 'LIKE', $like)
                ->orWhere('sender_name', 'LIKE', $like)
                ->orWhere('sender_email', 'LIKE', $like)
                ->orWhereIn('id', function ($sub) use ($like, $fullText, $against) {
                    $sub->select('thread_id')->from('emails')->where(function ($e) use ($like, $fullText, $against) {
                        if ($fullText) {
                            $e->whereRaw('MATCH(subject, body_plain) AGAINST(? IN BOOLEAN MODE)', [$against]);
                        } else {
                            $e->where('subject', 'LIKE', $like)->orWhere('body_plain', 'LIKE', $like);
                        }
                        $e->orWhere('from_email', 'LIKE', $like)->orWhere('from_name', 'LIKE', $like);
                    });
                })
                ->orWhereIn('id', function ($sub) use ($like) {
                    $sub->select('thread_id')->from('internal_notes')
                        ->where('type', 'user')->where('content', 'LIKE', $like);
                });
        });
    }

    /**
     * Normalize subject for searching
     * 
     * @param string $subject
     * @return string
     */
    private function normalizeSubject(string $subject): string
    {
        // Remove (repeated) reply/forward prefixes: Re:, AW:, Fwd:, WG:, Re[2]:
        $subject = preg_replace('/^(\s*(re|aw|fwd?|wg|antw|sv|vs)(\[\d+\])?\s*:\s*)+/iu', '', $subject) ?? $subject;
        $subject = preg_replace('/\s+/u', ' ', $subject) ?? $subject;
        $subject = trim($subject);
        
        return $subject;
    }
    
    /**
     * Save thread (Interface method)
     */
    public function save(Thread $thread): bool
    {
        try {
            $result = $thread->save();
            $this->logger->debug('ThreadRepository: Thread saved', ['thread_id' => $thread->id]);
            return $result;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to save thread', [
                'thread_id' => $thread->id ?? 'new',
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Delete thread (Interface method)
     */
    public function delete(int $id): bool
    {
        try {
            $thread = $this->find($id);
            
            if (!$thread) {
                $this->logger->warning('ThreadRepository: Thread not found for deletion', ['thread_id' => $id]);
                return false;
            }
            
            $result = $thread->delete();
            $this->logger->info('ThreadRepository: Thread deleted', ['thread_id' => $id]);
            return $result;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to delete thread', [
                'thread_id' => $id,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }
    
    /**
     * Count threads by status (Interface method)
     */
    public function countByStatus(string $status): int
    {
        try {
            $count = Thread::where('status', $status)->count();
            $this->logger->debug('ThreadRepository: Counted threads by status', [
                'status' => $status,
                'count' => $count
            ]);
            return $count;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to count threads', [
                'status' => $status,
                'error' => $e->getMessage()
            ]);
            return 0;
        }
    }
    
    /**
     * Find closed threads ready for archiving
     * 
     * @param \DateTime $cutoffTime Threads closed before this time will be archived
     * @return array Array of Thread models
     */
    public function findClosedForArchiving(\DateTime $cutoffTime): array
    {
        try {
            $threads = Thread::where('status', 'closed')
                ->where('closed_at', '<=', $cutoffTime->format('Y-m-d H:i:s'))
                ->whereNotNull('closed_at')
                ->get()
                ->all();
            
            $this->logger->debug('ThreadRepository: Found threads for archiving', [
                'count' => count($threads),
                'cutoff_time' => $cutoffTime->format('Y-m-d H:i:s')
            ]);
            
            return $threads;
        } catch (\Exception $e) {
            $this->logger->error('ThreadRepository: Failed to find threads for archiving', [
                'error' => $e->getMessage(),
                'cutoff_time' => $cutoffTime->format('Y-m-d H:i:s')
            ]);
            return [];
        }
    }
}
