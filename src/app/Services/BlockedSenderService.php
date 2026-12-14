<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use Carbon\Carbon;
use CiInbox\App\Models\Thread;
use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Log\LoggerInterface;

/**
 * Blocked senders ("digitales Hausrecht"): mail from these addresses or
 * domains is not imported into the inbox. Nothing is deleted on the mail
 * server and nothing is moved anywhere else.
 *
 * Every user can block the sender of a conversation (and archive it in
 * one go); admins see the list and can unblock.
 */
class BlockedSenderService
{
    /** @var array<string, true>|null */
    private ?array $patterns = null;

    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * 'spam@example.com' or '@example.com' (lower case), null if invalid.
     */
    public static function normalize(string $pattern): ?string
    {
        $pattern = strtolower(trim($pattern));
        if (str_starts_with($pattern, '@')) {
            $domain = substr($pattern, 1);
            return filter_var('x@' . $domain, FILTER_VALIDATE_EMAIL) ? '@' . $domain : null;
        }

        return filter_var($pattern, FILTER_VALIDATE_EMAIL) ? $pattern : null;
    }

    /**
     * Pattern that blocks $email, or null.
     */
    public function match(string $email): ?string
    {
        $email = strtolower(trim($email));
        if ($email === '' || !str_contains($email, '@')) {
            return null;
        }
        if ($this->patterns === null) {
            $this->patterns = array_fill_keys(Capsule::table('blocked_senders')->pluck('pattern')->all(), true);
        }
        $domain = '@' . substr($email, strrpos($email, '@') + 1);
        foreach ([$email, $domain] as $candidate) {
            if (isset($this->patterns[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Called by the import for a skipped mail (statistics for the admin list).
     */
    public function recordHit(string $pattern): void
    {
        Capsule::table('blocked_senders')->where('pattern', $pattern)->update([
            'blocked_count' => Capsule::raw('blocked_count + 1'),
            'last_blocked_at' => Carbon::now(),
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(): array
    {
        return Capsule::table('blocked_senders as b')
            ->leftJoin('users as u', 'u.id', '=', 'b.created_by')
            ->orderBy('b.pattern')
            ->get(['b.id', 'b.pattern', 'b.reason', 'b.blocked_count', 'b.last_blocked_at', 'b.created_at', 'u.name as created_by_name'])
            ->map(fn ($row) => (array) $row)
            ->all();
    }

    /**
     * @throws \InvalidArgumentException
     */
    public function add(string $pattern, ?string $reason, ?int $userId): string
    {
        $normalized = self::normalize($pattern);
        if ($normalized === null) {
            throw new \InvalidArgumentException('Bitte eine E-Mail-Adresse oder eine Domain wie @example.com angeben.');
        }
        if ($this->isOwnAddress($normalized)) {
            throw new \InvalidArgumentException('Eigene Team-Postfächer können nicht blockiert werden.');
        }

        $exists = Capsule::table('blocked_senders')->where('pattern', $normalized)->exists();
        if (!$exists) {
            Capsule::table('blocked_senders')->insert([
                'pattern' => $normalized,
                'reason' => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : null,
                'created_by' => $userId,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
            $this->logger->info('Sender blocked', ['pattern' => $normalized, 'user_id' => $userId]);
        }
        $this->patterns = null;

        return $normalized;
    }

    public function remove(int $id): bool
    {
        $pattern = Capsule::table('blocked_senders')->where('id', $id)->value('pattern');
        if ($pattern === null) {
            return false;
        }
        Capsule::table('blocked_senders')->where('id', $id)->delete();
        $this->patterns = null;
        $this->logger->info('Sender unblocked', ['pattern' => $pattern]);

        return true;
    }

    /**
     * Block the sender of a conversation (latest incoming mail) and archive
     * the conversation. $scope: 'address' or 'domain'.
     *
     * @return string the blocked pattern
     * @throws \InvalidArgumentException
     */
    public function blockThreadSender(int $threadId, string $scope, ?string $reason, ?int $userId): string
    {
        $from = Capsule::table('emails')
            ->where('thread_id', $threadId)
            ->where('direction', 'incoming')
            ->orderByDesc('sent_at')
            ->value('from_email');
        if (!$from) {
            throw new \InvalidArgumentException('Diese Konversation hat keinen externen Absender.');
        }
        $from = strtolower((string) $from);
        $pattern = $scope === 'domain' ? '@' . substr($from, strrpos($from, '@') + 1) : $from;

        $pattern = $this->add($pattern, $reason, $userId);

        $thread = Thread::find($threadId);
        if ($thread && $thread->status !== 'archived') {
            $thread->status = 'archived';
            $thread->save();
        }

        return $pattern;
    }

    private function isOwnAddress(string $pattern): bool
    {
        $own = Capsule::table('imap_accounts')->where('is_shared', true)->pluck('email')
            ->map(fn ($e) => strtolower((string) $e))->all();
        foreach ($own as $address) {
            if ($pattern === $address || $pattern === '@' . substr($address, strrpos($address, '@') + 1)) {
                return true;
            }
        }

        return false;
    }
}
