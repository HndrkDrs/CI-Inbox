<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\Core\Env;
use Psr\Log\LoggerInterface;

/**
 * Stores attachment contents of imported mails on disk.
 *
 * Layout: data/uploads/attachments/{email_id}/{index}.bin. File names are
 * never taken from the mail (no path tricks); the original name lives in
 * emails.attachment_metadata. data/ is outside the web root and blocked by
 * .htaccess, downloads go through the API with a login check.
 *
 * Attachments larger than ATTACHMENT_MAX_MB (default 25) are listed but not
 * stored, to protect the webspace quota.
 */
class AttachmentStorage
{
    private string $baseDir;

    public function __construct(
        private LoggerInterface $logger,
        ?string $baseDir = null
    ) {
        $this->baseDir = $baseDir ?? dirname(__DIR__, 3) . '/data/uploads/attachments';
    }

    public function maxBytes(): int
    {
        $mb = (float) (Env::get('ATTACHMENT_MAX_MB', '25') ?? 25);

        return (int) max(0, $mb * 1024 * 1024);
    }

    /**
     * Store one attachment. Returns false if it was skipped (too large or
     * not writable); the caller keeps the metadata either way.
     */
    public function store(int $emailId, int $index, string $content): bool
    {
        if (strlen($content) > $this->maxBytes()) {
            $this->logger->info('Attachment not stored (too large)', [
                'email_id' => $emailId,
                'index' => $index,
                'size' => strlen($content),
            ]);
            return false;
        }

        $dir = $this->dir($emailId);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logger->error('Attachment directory not writable', ['dir' => $dir]);
            return false;
        }

        if (@file_put_contents($this->file($emailId, $index), $content, LOCK_EX) === false) {
            $this->logger->error('Attachment could not be written', ['email_id' => $emailId, 'index' => $index]);
            return false;
        }

        return true;
    }

    /**
     * Absolute path of a stored attachment, or null.
     */
    public function path(int $emailId, int $index): ?string
    {
        $file = $this->file($emailId, $index);

        return is_file($file) ? $file : null;
    }

    public function deleteForEmail(int $emailId): void
    {
        $dir = $this->dir($emailId);
        foreach (glob($dir . '/*.bin') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    /**
     * Remove stored files whose email no longer exists (threads/emails can be
     * deleted with plain SQL, which fires no model events).
     *
     * @param callable(int[]): int[] $existingIds returns which of the given ids exist
     * @return int number of removed email directories
     */
    public function purgeOrphans(callable $existingIds): int
    {
        $ids = [];
        foreach (glob($this->baseDir . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (ctype_digit(basename($dir))) {
                $ids[] = (int) basename($dir);
            }
        }
        if ($ids === []) {
            return 0;
        }

        $orphans = array_diff($ids, $existingIds($ids));
        foreach ($orphans as $id) {
            $this->deleteForEmail($id);
        }

        return count($orphans);
    }

    private function dir(int $emailId): string
    {
        return $this->baseDir . '/' . $emailId;
    }

    private function file(int $emailId, int $index): string
    {
        return $this->dir($emailId) . '/' . $index . '.bin';
    }
}
