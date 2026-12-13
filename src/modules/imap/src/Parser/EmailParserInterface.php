<?php
namespace CiInbox\Modules\Imap\Parser;

use CiInbox\Modules\Imap\ImapMessageInterface;

/**
 * Email Parser Interface
 * 
 * Contract for parsing email messages into structured data.
 */
interface EmailParserInterface {
    /**
     * Parse an IMAP message
     * 
     * @param ImapMessageInterface $message The IMAP message to parse
     * @return ParsedEmail The parsed email data
     * @throws \Exception If parsing fails
     */
    public function parseMessage(ImapMessageInterface $message): ParsedEmail;
    
    /**
     * Parse raw email string (RFC 822)
     * 
     * @param string $rawEmail The raw email content
     * @return ParsedEmail The parsed email data
     * @throws \Exception If parsing fails
     */
    public function parseRawEmail(string $rawEmail): ParsedEmail;
}
