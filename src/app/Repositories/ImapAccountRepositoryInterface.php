<?php

declare(strict_types=1);

namespace CiInbox\App\Repositories;

use CiInbox\App\Models\ImapAccount;

/**
 * IMAP Account Repository Interface
 * 
 * Defines the contract for IMAP account data access operations.
 * All IMAP account persistence logic must go through this interface.
 */
interface ImapAccountRepositoryInterface
{
    /**
     * Find an IMAP account by ID.
     */
    public function find(int $id): ?ImapAccount;

    /**
     * Find an IMAP account by email address and user ID.
     */
    public function findByEmail(string $email, int $userId): ?ImapAccount;

    /**
     * Get all IMAP accounts for a specific user.
     */
    public function getAllByUser(int $userId): array;

    /**
     * Get all active IMAP accounts.
     */
    public function getActiveAccounts(): array;

    /**
     * Active accounts of the shared team inbox (the only ones imported).
     *
     * @return ImapAccount[]
     */
    public function getActiveSharedAccounts(): array;

    /**
     * The shared team inbox account (Admin > IMAP), active or not.
     */
    public function findShared(): ?ImapAccount;

    /**
     * Create a new IMAP account.
     */
    public function create(array $data): ImapAccount;

    /**
     * Update an existing IMAP account.
     */
    public function update(int $id, array $data): bool;

    /**
     * Delete an IMAP account by ID.
     */
    public function delete(int $id): bool;

    /**
     * Update the last sync timestamp and optional error message.
     */
    public function updateLastSync(int $id, ?string $error = null): bool;

    /**
     * Deactivate an IMAP account with a reason.
     */
    public function deactivate(int $id, string $reason): bool;

    /**
     * Activate an IMAP account.
     */
    public function activate(int $id): bool;

    /**
     * Set an IMAP account as default for a user.
     */
    public function setDefault(int $id, int $userId): bool;

    /**
     * Count the number of active accounts.
     */
    public function countActiveAccounts(): int;

    /**
     * Get all accounts that have sync errors.
     */
    public function getAccountsWithErrors(): array;

    /**
     * Get accounts that haven't synced within a threshold.
     */
    public function getStaleAccounts(int $minutesThreshold = 60): array;
}
