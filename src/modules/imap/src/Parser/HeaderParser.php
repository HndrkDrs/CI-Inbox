<?php
declare(strict_types=1);

namespace CiInbox\Modules\Imap\Parser;

use CiInbox\Modules\Imap\ImapMessageInterface;
use CiInbox\Modules\Logger\LoggerService;

/**
 * Header Parser
 *
 * Collects the header fields the import needs. Decoding (RFC 2047,
 * charsets) already happened in the IMAP message, so this only
 * normalises: addresses become ['email' => ..., 'name' => ...] arrays,
 * Message-IDs keep the "<id@host>" form.
 */
class HeaderParser {
    public function __construct(
        private LoggerService $logger
    ) {}

    /**
     * @return array{message_id: string, subject: string, from: array{email: string, name: string}, to: array, cc: array, bcc: array, date: \DateTime, in_reply_to: ?string, references: array}
     */
    public function parseHeaders(ImapMessageInterface $message): array {
        $headers = [
            'message_id' => $message->getMessageId(),
            'subject' => $this->extractSubject($message),
            'from' => $message->getFrom(),
            'to' => $this->filterAddresses($message->getTo()),
            'cc' => $this->filterAddresses($message->getCc()),
            'bcc' => $this->filterAddresses($message->getBcc()),
            'date' => $message->getDate(),
            'in_reply_to' => $message->getInReplyTo(),
            'references' => $message->getReferences(),
        ];

        if ($headers['from']['email'] === '') {
            $this->logger->warning('Email without From address', ['uid' => $message->getUid()]);
        }

        return $headers;
    }

    public function extractSubject(ImapMessageInterface $message): string {
        $subject = trim(preg_replace('/\s+/u', ' ', $message->getSubject()) ?? '');

        return $subject !== '' ? $subject : '(Kein Betreff)';
    }

    /**
     * Drop entries without a usable address (e.g. "undisclosed-recipients:;").
     *
     * @param array<int, array{email: string, name: string}> $addresses
     * @return array<int, array{email: string, name: string}>
     */
    private function filterAddresses(array $addresses): array {
        return array_values(array_filter(
            $addresses,
            fn (array $a) => str_contains($a['email'] ?? '', '@')
        ));
    }
}
