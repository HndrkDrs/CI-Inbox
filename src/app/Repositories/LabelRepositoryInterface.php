<?php

declare(strict_types=1);

namespace CiInbox\App\Repositories;

/**
 * Label Repository Interface
 * 
 * Defines the contract for label data access operations.
 * All label-related persistence logic must go through this interface.
 */
interface LabelRepositoryInterface
{
    /**
     * Find a label by ID.
     */
    public function find(int $id): ?object;

    /**
     * Find a label by name.
     */
    public function findByName(string $name): ?object;

    /**
     * Get all labels, optionally filtered by system/custom.
     */
    public function getAll(?bool $systemOnly = null): array;

    /**
     * Get only system labels.
     */
    public function getSystemLabels(): array;

    /**
     * Get only custom (user-created) labels.
     */
    public function getCustomLabels(): array;

    /**
     * Create a new label.
     *
     * @return int The ID of the created label
     */
    public function create(array $data): int;

    /**
     * Update an existing label.
     */
    public function update(int $id, array $data): bool;

    /**
     * Delete a label by ID.
     */
    public function delete(int $id): bool;

    /**
     * Attach a label to a thread.
     */
    public function attachToThread(int $threadId, int $labelId): bool;

    /**
     * Detach a label from a thread.
     */
    public function detachFromThread(int $threadId, int $labelId): bool;

    /**
     * Get all labels for a specific thread.
     */
    public function getThreadLabels(int $threadId): array;

    /**
     * Get all threads that have a specific label.
     */
    public function getThreadsByLabel(int $labelId): array;

    /**
     * Get the thread count for a specific label.
     */
    public function getThreadCountByLabel(int $labelId): int;

    /**
     * Get all labels with their associated thread counts.
     */
    public function getAllWithThreadCount(): array;

    /**
     * Detach all labels from a specific thread.
     *
     * @return int Number of detached labels
     */
    public function detachAllFromThread(int $threadId): int;

    /**
     * Check if a thread has a specific label attached.
     */
    public function threadHasLabel(int $threadId, int $labelId): bool;
}
