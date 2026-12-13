<?php
declare(strict_types=1);

namespace CiInbox\Modules\Imap\Parser;

use CiInbox\Modules\Imap\ImapMessageInterface;
use CiInbox\Modules\Logger\LoggerService;

class ThreadingParser {
    public function __construct(
        private LoggerService $logger
    ) {}

    public function parseThreading(ImapMessageInterface $message): ThreadingInfo {
        return new ThreadingInfo(
            messageId: $message->getMessageId(),
            inReplyTo: $message->getInReplyTo(),
            references: $message->getReferences()
        );
    }

    public function parseThreadingFromHeaders(array $headers): ThreadingInfo {
        return new ThreadingInfo(
            messageId: $headers['message_id'] ?? '',
            inReplyTo: $headers['in_reply_to'] ?? null,
            references: $headers['references'] ?? []
        );
    }
}
