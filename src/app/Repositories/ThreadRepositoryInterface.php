<?php

declare(strict_types=1);

namespace CiInbox\App\Repositories;

use CiInbox\App\Models\Thread;
use Illuminate\Support\Collection;

/**
 * Thread Repository Interface
 * 
 * Defines operations for thread data access
 */
interface ThreadRepositoryInterface
{
    /**
     * Find thread by ID (with relations)
     *
     * @param int $id
     * @return Thread|null
     */
    public function find(int $id): ?Thread;

    /**
     * Find thread by ID
     *
     * @param int $id
     * @return Thread|null
     */
    public function findById(int $id): ?Thread;

    /**
     * Find thread by thread UID
     *
     * @param string $threadUid
     * @return Thread|null
     */
    public function findByThreadUid(string $threadUid): ?Thread;

    /**
     * Find thread by subject within a time window
     *
     * @param string $subject E-Mail subject
     * @param \DateTime $date Reference date
     * @param int $windowDays Days to look back (default 30)
     * @return int|null Thread ID if found
     */
    public function findBySubjectAndTimeWindow(string $subject, \DateTime $date, int $windowDays = 30, ?int $mailboxId = null): ?int;

    /**
     * Find all threads with optional filters
     *
     * @param array $filters
     * @return Collection
     */
    public function findAll(array $filters = []): Collection;

    /**
     * Create a new thread
     *
     * @param array $data Thread attributes
     * @return Thread
     */
    public function create(array $data): Thread;

    /**
     * Save thread
     *
     * @param Thread $thread
     * @return bool
     */
    public function save(Thread $thread): bool;

    /**
     * Delete thread
     *
     * @param int $id
     * @return bool
     */
    public function delete(int $id): bool;

    /**
     * Count threads by status
     *
     * @param string $status
     * @return int
     */
    public function countByStatus(string $status): int;
}
