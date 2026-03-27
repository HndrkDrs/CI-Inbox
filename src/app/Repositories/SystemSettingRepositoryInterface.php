<?php

declare(strict_types=1);

namespace CiInbox\App\Repositories;

use CiInbox\App\Models\SystemSetting;

/**
 * System Setting Repository Interface
 * 
 * Defines the contract for system settings data access operations.
 * All system settings persistence logic must go through this interface.
 */
interface SystemSettingRepositoryInterface
{
    /**
     * Get a system setting by key.
     */
    public function get(string $key): ?SystemSetting;

    /**
     * Get the value of a setting, with an optional default.
     */
    public function getValue(string $key, mixed $default = null): mixed;

    /**
     * Set a system setting value.
     */
    public function set(string $key, mixed $value, bool $encrypt = false, string $type = 'string'): SystemSetting;

    /**
     * Get all settings matching a key prefix.
     */
    public function getByPrefix(string $prefix): array;

    /**
     * Update multiple settings at once.
     */
    public function updateMultiple(array $settings): void;

    /**
     * Get all system settings.
     */
    public function getAll(): array;
}
