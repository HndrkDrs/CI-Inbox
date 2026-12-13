<?php
declare(strict_types=1);

namespace CiInbox\Modules\Imap\Parser;

use CiInbox\Modules\Imap\ImapMessageInterface;
use CiInbox\Modules\Logger\LoggerService;

/**
 * Body Parser
 *
 * The IMAP message already decodes transfer encodings and charsets.
 */
class BodyParser {
    public function __construct(
        private LoggerService $logger
    ) {}

    /**
     * @return array{text: ?string, html: ?string}
     */
    public function parseBody(ImapMessageInterface $message): array {
        $text = $message->getBodyText();
        $html = $message->getBodyHtml();

        $this->logger->debug('Body parsed', [
            'uid' => $message->getUid(),
            'text_length' => strlen($text),
            'html_length' => strlen($html),
        ]);

        return [
            'text' => trim($text) !== '' ? $text : null,
            'html' => trim($html) !== '' ? $html : null,
        ];
    }
}
