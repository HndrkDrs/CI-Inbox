<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

/**
 * Brute-force protection for login, 2FA and password reset.
 *
 * Counts failed attempts in a sliding window, separately per account
 * (stops slow attacks from many IPs) and per client IP (stops password
 * spraying across accounts). File based, so it works on shared hosting
 * without extra services; files live in data/cache/throttle.
 *
 * Default limits (attempts per window):
 *   login:account  5 / 15 min      login:ip  20 / 15 min
 *   reset:account  3 / 60 min      reset:ip  10 / 60 min
 *   login:device  10 / 15 min  (browser with a valid DeviceCookie; counted
 *                               instead of login:account, so a known browser
 *                               is not locked out by attacks on the address)
 */
class LoginThrottle
{
    /** @var array<string, array{0: int, 1: int}> scope => [max attempts, window seconds] */
    public const LIMITS = [
        'login:account' => [5, 900],
        'login:ip' => [20, 900],
        'login:device' => [10, 900],
        'reset:account' => [3, 3600],
        'reset:ip' => [10, 3600],
    ];

    private string $dir;

    /** @var \Closure(): int */
    private \Closure $clock;

    /**
     * @param array<string, array{0: int, 1: int}> $limits
     */
    public function __construct(
        ?string $storageDir = null,
        private array $limits = self::LIMITS,
        ?\Closure $clock = null
    ) {
        $this->dir = $storageDir ?? dirname(__DIR__, 3) . '/data/cache/throttle';
        $this->clock = $clock ?? fn (): int => time();
    }

    /**
     * Seconds until the next attempt is allowed (0 = allowed now).
     * Pass every scope that applies, e.g. account and IP.
     *
     * @param array<string, string> $subjects scope => identifier
     */
    public function retryAfter(array $subjects): int
    {
        $wait = 0;
        foreach ($subjects as $scope => $id) {
            [$max, $window] = $this->limit($scope);
            $attempts = $this->attempts($scope, $id, $window);
            if (count($attempts) >= $max) {
                $oldestRelevant = $attempts[count($attempts) - $max];
                $wait = max($wait, $oldestRelevant + $window - ($this->clock)());
            }
        }

        return max(0, $wait);
    }

    /**
     * Record a failed attempt.
     *
     * @param array<string, string> $subjects scope => identifier
     */
    public function hit(array $subjects): void
    {
        foreach ($subjects as $scope => $id) {
            [, $window] = $this->limit($scope);
            $this->update($scope, $id, function (array $attempts) use ($window): array {
                $attempts = $this->prune($attempts, $window);
                $attempts[] = ($this->clock)();

                return $attempts;
            });
        }
    }

    /**
     * Forget failed attempts, e.g. after a successful login.
     */
    public function clear(string $scope, string $id): void
    {
        @unlink($this->file($scope, $id));
    }

    /**
     * Normalised identifier for an account (case-insensitive e-mail).
     */
    public static function account(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function limit(string $scope): array
    {
        if (!isset($this->limits[$scope])) {
            throw new \InvalidArgumentException("Unknown throttle scope: {$scope}");
        }

        return $this->limits[$scope];
    }

    /**
     * @return int[] timestamps inside the window, oldest first
     */
    private function attempts(string $scope, string $id, int $window): array
    {
        $file = $this->file($scope, $id);
        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return $this->prune(is_array($data) ? $data : [], $window);
    }

    /**
     * @param int[] $attempts
     * @return int[]
     */
    private function prune(array $attempts, int $window): array
    {
        $from = ($this->clock)() - $window;
        $attempts = array_values(array_filter(
            array_map('intval', $attempts),
            fn (int $t) => $t > $from
        ));
        sort($attempts);

        return $attempts;
    }

    /**
     * @param callable(int[]): int[] $change
     */
    private function update(string $scope, string $id, callable $change): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            error_log('LoginThrottle: storage not writable: ' . $this->dir);
            return;
        }

        $handle = @fopen($this->file($scope, $id), 'c+');
        if ($handle === false) {
            error_log('LoginThrottle: cannot open throttle file');
            return;
        }

        try {
            flock($handle, LOCK_EX);
            $data = json_decode((string) stream_get_contents($handle), true);
            $attempts = $change(is_array($data) ? $data : []);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($attempts));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function file(string $scope, string $id): string
    {
        // Hashed: no e-mail addresses or IPs in file names
        return $this->dir . '/' . str_replace(':', '-', $scope) . '-' . hash('sha256', $id) . '.json';
    }
}
