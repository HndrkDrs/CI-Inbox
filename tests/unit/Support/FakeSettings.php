<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Support;

use CiInbox\App\Models\SystemSetting;
use CiInbox\App\Repositories\SystemSettingRepositoryInterface;

/**
 * In-memory system settings.
 */
final class FakeSettings implements SystemSettingRepositoryInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    public function get(string $key): ?SystemSetting
    {
        return null;
    }

    public function getValue(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function set(string $key, mixed $value, bool $encrypt = false, string $type = 'string'): SystemSetting
    {
        $this->values[$key] = $value;

        return new SystemSetting();
    }

    public function getByPrefix(string $prefix): array
    {
        $result = [];
        foreach ($this->values as $key => $value) {
            if (str_starts_with($key, $prefix)) {
                $result[substr($key, strlen($prefix))] = $value;
            }
        }

        return $result;
    }

    public function updateMultiple(array $settings): void
    {
        foreach ($settings as $key => $value) {
            $this->values[$key] = $value;
        }
    }

    public function getAll(): array
    {
        return $this->values;
    }
}
