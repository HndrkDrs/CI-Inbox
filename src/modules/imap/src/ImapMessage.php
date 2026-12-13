<?php

declare(strict_types=1);

namespace CiInbox\Modules\Imap;

use DirectoryTree\ImapEngine\Address;
use DirectoryTree\ImapEngine\Attachment;
use DirectoryTree\ImapEngine\MessageInterface as EngineMessage;

/**
 * Read-only view of an IMAP message fetched with ImapEngine.
 *
 * MIME decoding (charsets, quoted-printable/base64, RFC 2047/2231 names)
 * is done by ImapEngine's parser; all strings returned here are UTF-8.
 * Message-IDs are normalised to the "<id@host>" form that outgoing mails
 * use, so replies can be matched against stored messages.
 */
class ImapMessage implements ImapMessageInterface
{
    private ?array $attachments = null;

    public function __construct(
        private EngineMessage $message
    ) {}

    public function getUid(): string
    {
        try {
            return (string) $this->message->uid();
        } catch (\Throwable) {
            return '0'; // e.g. a parsed .eml file
        }
    }

    public function getMessageId(): string
    {
        $id = self::normalizeMessageId($this->message->messageId());
        if ($id !== null) {
            return $id;
        }

        // No Message-ID header: derive a stable one from the raw headers so
        // the same mail is not imported twice.
        return '<' . sha1($this->getRawHeaders()) . '@no-message-id.ci-inbox>';
    }

    public function getInReplyTo(): ?string
    {
        $ids = $this->message->inReplyTo();

        return self::normalizeMessageId($ids[0] ?? null);
    }

    public function getReferences(): array
    {
        $header = $this->message->header('References');
        if ($header === null) {
            return [];
        }

        $ids = [];
        foreach ($header->getParts() as $part) {
            $id = self::normalizeMessageId($part->getValue());
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        // Fallback for headers the parser could not split
        if ($ids === [] && preg_match_all('/<[^<>\s]+>/', (string) $header->getRawValue(), $m)) {
            $ids = $m[0];
        }

        return array_values(array_unique($ids));
    }

    public function getSubject(): string
    {
        return self::clean($this->message->subject() ?? '');
    }

    public function getFrom(): array
    {
        $from = $this->message->from() ?? $this->message->sender();

        return $from !== null ? self::address($from) : ['email' => '', 'name' => ''];
    }

    public function getTo(): array
    {
        return array_map([self::class, 'address'], $this->message->to());
    }

    public function getCc(): array
    {
        return array_map([self::class, 'address'], $this->message->cc());
    }

    public function getBcc(): array
    {
        return array_map([self::class, 'address'], $this->message->bcc());
    }

    public function getDate(): \DateTime
    {
        try {
            $date = $this->message->date();
        } catch (\Throwable) {
            $date = null;
        }

        $result = $date !== null
            ? \DateTime::createFromInterface($date)
            : new \DateTime();

        return $result->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getBodyText(): string
    {
        return self::clean($this->message->text() ?? '');
    }

    public function getBodyHtml(): string
    {
        return self::clean($this->message->html() ?? '');
    }

    /**
     * @return array<int, array{filename: string, size: int, mime_type: string, content: string, content_id: ?string, inline: bool}>
     */
    public function getAttachments(): array
    {
        if ($this->attachments !== null) {
            return $this->attachments;
        }

        $this->attachments = [];
        foreach ($this->message->attachments() as $index => $attachment) {
            /** @var Attachment $attachment */
            $content = $attachment->contents();
            $filename = self::clean((string) $attachment->filename());
            if ($filename === '') {
                $extension = $attachment->extension();
                $filename = 'attachment-' . ($index + 1) . ($extension ? '.' . $extension : '');
            }

            $this->attachments[] = [
                'filename' => $filename,
                'size' => strlen($content),
                'mime_type' => strtolower($attachment->contentType()),
                'content' => $content,
                'content_id' => $attachment->contentId() ? trim($attachment->contentId(), '<> ') : null,
                'inline' => strtolower((string) $attachment->contentDisposition()) === 'inline',
            ];
        }

        return $this->attachments;
    }

    public function hasAttachments(): bool
    {
        return $this->getAttachments() !== [];
    }

    public function getRawHeaders(): string
    {
        if (method_exists($this->message, 'head')) {
            return (string) $this->message->head();
        }

        $raw = (string) $this->message;
        $end = strpos($raw, "\r\n\r\n");
        $end = $end === false ? strpos($raw, "\n\n") : $end;

        return $end === false ? $raw : substr($raw, 0, $end);
    }

    public function getHeader(string $header): ?string
    {
        return $this->message->header($header)?->getValue();
    }

    public function isUnread(): bool
    {
        return !$this->message->isSeen();
    }

    public function isFlagged(): bool
    {
        return $this->message->isFlagged();
    }

    public function getSize(): int
    {
        return (int) ($this->message->size() ?? 0);
    }

    public function toArray(): array
    {
        return [
            'uid' => $this->getUid(),
            'message_id' => $this->getMessageId(),
            'in_reply_to' => $this->getInReplyTo(),
            'references' => $this->getReferences(),
            'subject' => $this->getSubject(),
            'from' => $this->getFrom(),
            'to' => $this->getTo(),
            'cc' => $this->getCc(),
            'date' => $this->getDate()->format('Y-m-d H:i:s'),
            'body_text' => $this->getBodyText(),
            'body_html' => $this->getBodyHtml(),
            'attachments' => array_map(
                fn (array $a) => array_diff_key($a, ['content' => true]),
                $this->getAttachments()
            ),
            'is_unread' => $this->isUnread(),
            'is_flagged' => $this->isFlagged(),
            'size' => $this->getSize(),
        ];
    }

    /**
     * "<id@host>" form, or null for empty input.
     */
    public static function normalizeMessageId(?string $id): ?string
    {
        $id = trim((string) $id, " \t\r\n<>");

        return $id === '' ? null : '<' . $id . '>';
    }

    /**
     * @return array{email: string, name: string}
     */
    private static function address(Address $address): array
    {
        return [
            'email' => strtolower(trim($address->email())),
            'name' => self::clean($address->name()),
        ];
    }

    /**
     * Guarantee valid UTF-8 (broken or mislabelled charsets happen).
     */
    private static function clean(string $value): string
    {
        if ($value === '' || mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
