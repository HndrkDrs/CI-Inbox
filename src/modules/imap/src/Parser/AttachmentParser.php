<?php
declare(strict_types=1);

namespace CiInbox\Modules\Imap\Parser;

use CiInbox\Modules\Imap\ImapMessageInterface;
use CiInbox\Modules\Logger\LoggerService;

/**
 * Attachment Parser
 *
 * Turns the decoded attachment parts of a message into Attachment objects.
 * Filenames are reduced to a safe basename.
 */
class AttachmentParser {
    public function __construct(
        private LoggerService $logger
    ) {}

    /**
     * @return Attachment[]
     */
    public function parseAttachments(ImapMessageInterface $message): array {
        $attachments = [];

        foreach ($message->getAttachments() as $part) {
            $attachments[] = new Attachment(
                filename: $this->sanitizeFilename((string) ($part['filename'] ?? '')),
                mimeType: (string) ($part['mime_type'] ?? 'application/octet-stream'),
                size: (int) ($part['size'] ?? 0),
                encoding: 'binary',
                content: (string) ($part['content'] ?? ''),
                contentId: $part['content_id'] ?? null,
                isInline: (bool) ($part['inline'] ?? false)
            );
        }

        if ($attachments !== []) {
            $this->logger->debug('Attachments parsed', [
                'uid' => $message->getUid(),
                'count' => count($attachments),
            ]);
        }

        return $attachments;
    }

    public function sanitizeFilename(string $filename): string {
        $filename = str_replace(['\\', "\0"], ['/', ''], $filename);
        $filename = basename($filename);
        $filename = preg_replace('/[\x00-\x1F\x7F]/u', '', $filename) ?? '';
        $filename = trim($filename, " .");

        return $filename !== '' ? mb_substr($filename, 0, 200) : 'unnamed';
    }
}
