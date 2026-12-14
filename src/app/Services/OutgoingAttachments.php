<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use Psr\Http\Message\UploadedFileInterface;

/**
 * Files attached to a reply, forward or new mail (multipart upload).
 *
 * Checks upload errors and size (ATTACHMENT_MAX_MB per file and in total),
 * moves the files to a private temp folder and gives PHPMailer paths.
 * After sending, attach() stores them with the e-mail so they can be
 * downloaded from the thread like received attachments.
 */
class OutgoingAttachments
{
    /** @var array<int, array{path: string, name: string, mime_type: string, size: int}> */
    private array $files = [];

    public function __construct(
        private AttachmentStorage $storage,
        private ?string $tmpDir = null
    ) {
        $this->tmpDir ??= dirname(__DIR__, 3) . '/data/cache/outgoing';
    }

    /**
     * @param UploadedFileInterface[]|UploadedFileInterface|null $uploads
     * @return array<int, array{path: string, name: string, mime_type: string, size: int}>
     * @throws \InvalidArgumentException with a message for the user
     */
    public function accept(mixed $uploads): array
    {
        $uploads = $uploads instanceof UploadedFileInterface ? [$uploads] : (array) ($uploads ?? []);
        $max = $this->storage->maxBytes();
        $total = 0;

        foreach ($uploads as $upload) {
            if (!$upload instanceof UploadedFileInterface || $upload->getError() === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $name = self::cleanName((string) $upload->getClientFilename());
            if ($upload->getError() === UPLOAD_ERR_INI_SIZE || $upload->getError() === UPLOAD_ERR_FORM_SIZE) {
                throw new \InvalidArgumentException("„{$name}“ ist größer als der Webserver erlaubt (upload_max_filesize).");
            }
            if ($upload->getError() !== UPLOAD_ERR_OK) {
                throw new \InvalidArgumentException("„{$name}“ konnte nicht hochgeladen werden.");
            }
            $size = (int) $upload->getSize();
            $total += $size;
            if ($size > $max || $total > $max) {
                throw new \InvalidArgumentException(sprintf('Anhänge sind zusammen höchstens %d MB groß.', (int) round($max / 1048576)));
            }

            if (!is_dir($this->tmpDir) && !@mkdir($this->tmpDir, 0775, true) && !is_dir($this->tmpDir)) {
                throw new \RuntimeException('Temp folder for attachments not writable');
            }
            $path = $this->tmpDir . '/' . bin2hex(random_bytes(16));
            $upload->moveTo($path);

            $this->files[] = [
                'path' => $path,
                'name' => $name,
                'mime_type' => (string) ($upload->getClientMediaType() ?: 'application/octet-stream'),
                'size' => $size,
            ];
        }

        return $this->files;
    }

    /**
     * For EmailMessage::$attachments (PHPMailer addAttachment)
     *
     * @return array<int, array{path: string, name: string}>
     */
    public function forMessage(): array
    {
        return array_map(fn (array $f) => ['path' => $f['path'], 'name' => $f['name']], $this->files);
    }

    /**
     * Store the files with the sent e-mail; returns attachment_metadata.
     *
     * @return array<int, array<string, mixed>>
     */
    public function storeFor(int $emailId): array
    {
        $metadata = [];
        foreach ($this->files as $index => $file) {
            $content = (string) @file_get_contents($file['path']);
            $metadata[] = [
                'filename' => $file['name'],
                'mime_type' => $file['mime_type'],
                'size' => $file['size'],
                'content_id' => null,
                'is_inline' => false,
                'stored' => $this->storage->store($emailId, $index, $content),
            ];
        }

        return $metadata;
    }

    /**
     * Delete the temp files (always call, also after errors).
     */
    public function cleanup(): void
    {
        foreach ($this->files as $file) {
            @unlink($file['path']);
        }
        $this->files = [];
    }

    public function isEmpty(): bool
    {
        return $this->files === [];
    }

    /**
     * File name without path parts or control characters.
     */
    public static function cleanName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1F\x7F"]/u', '', $name) ?? '';
        $name = trim($name);

        return $name !== '' ? mb_substr($name, 0, 200) : 'anhang';
    }
}
