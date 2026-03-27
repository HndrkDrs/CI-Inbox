<?php

declare(strict_types=1);

namespace CiInbox\App\Repositories;

use CiInbox\App\Models\Signature;
use Illuminate\Support\Collection;

/**
 * Signature Repository Interface
 * 
 * Defines the contract for email signature data access operations.
 * All signature persistence logic must go through this interface.
 */
interface SignatureRepositoryInterface
{
    /**
     * Get all personal signatures for a user.
     */
    public function getPersonalSignatures(int $userId): Collection;

    /**
     * Get all global signatures.
     */
    public function getGlobalSignatures(): Collection;

    /**
     * Find a signature by ID.
     */
    public function find(int $id): ?Signature;

    /**
     * Find a signature by ID, scoped to user or global.
     */
    public function findByUserOrGlobal(int $id, ?int $userId = null): ?Signature;

    /**
     * Get the default signature for a user (or global default).
     */
    public function getDefaultSignature(?int $userId = null): ?Signature;

    /**
     * Create a new signature.
     */
    public function create(array $data): Signature;

    /**
     * Update an existing signature.
     */
    public function update(int $id, array $data): bool;

    /**
     * Delete a signature by ID.
     */
    public function delete(int $id): bool;

    /**
     * Set a signature as the default.
     */
    public function setAsDefault(int $id, ?int $userId = null): bool;

    /**
     * Check whether SMTP is configured in system settings.
     */
    public function isSmtpConfigured(): bool;
}
