<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Modules;

use CiInbox\Modules\Imap\ImapClient;
use CiInbox\Modules\Imap\ImapMessage;
use CiInbox\Modules\Imap\Parser\EmailParser;
use CiInbox\Modules\Imap\Parser\ParsedEmail;
use CiInbox\Modules\Logger\LoggerService;
use DirectoryTree\ImapEngine\FileMessage;
use PHPUnit\Framework\TestCase;

/**
 * Import pipeline without a mail server: raw RFC 822 mails go through
 * ImapEngine's parser, ImapMessage and EmailParser, exactly like fetched
 * IMAP messages do.
 */
final class ImapMessageParsingTest extends TestCase
{
    private EmailParser $parser;

    protected function setUp(): void
    {
        $this->parser = new EmailParser(new LoggerService(sys_get_temp_dir() . '/ci-inbox-test-logs', 'error'));
    }

    private function parse(string $raw): ParsedEmail
    {
        return $this->parser->parseRawEmail(str_replace("\n", "\r\n", $raw));
    }

    public function testPlainUtf8MailWithEncodedSender(): void
    {
        $email = $this->parse(<<<'MAIL'
            From: =?UTF-8?Q?Anna_M=C3=BCller?= <Anna@Example.com>
            To: team@example.org, "Builder, Bob" <bob@example.com>
            Cc: undisclosed-recipients:;
            Subject: =?UTF-8?Q?Anfrage_=C3=BCber_=C3=96ffnungszeiten?=
            Message-ID: <plain-1@example.com>
            Date: Sat, 12 Dec 2026 10:00:00 +0100
            Content-Type: text/plain; charset=utf-8
            Content-Transfer-Encoding: 8bit

            Hallo Team,
            wann habt ihr geöffnet?
            MAIL);

        $this->assertSame('<plain-1@example.com>', $email->messageId);
        $this->assertSame('Anfrage über Öffnungszeiten', $email->subject);
        $this->assertSame(['email' => 'anna@example.com', 'name' => 'Anna Müller'], $email->from);
        $this->assertSame([
            ['email' => 'team@example.org', 'name' => ''],
            ['email' => 'bob@example.com', 'name' => 'Builder, Bob'],
        ], $email->to);
        $this->assertSame([], $email->cc);
        $this->assertStringContainsString('wann habt ihr geöffnet?', (string) $email->bodyText);
        $this->assertNull($email->bodyHtml);
        $this->assertSame('2026-12-12 09:00:00', $email->date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function testLatin1QuotedPrintableIsConvertedToUtf8(): void
    {
        $email = $this->parse(<<<'MAIL'
            From: =?ISO-8859-1?Q?J=FCrgen?= <juergen@example.com>
            To: team@example.org
            Subject: =?ISO-8859-1?Q?Gr=FC=DFe_aus_K=F6ln?=
            Message-ID: <latin-1@example.com>
            Content-Type: text/plain; charset=ISO-8859-1
            Content-Transfer-Encoding: quoted-printable

            Sch=F6ne Gr=FC=DFe
            MAIL);

        $this->assertSame('Grüße aus Köln', $email->subject);
        $this->assertSame('Jürgen', $email->from['name']);
        $this->assertSame('Schöne Grüße', trim((string) $email->bodyText));
    }

    public function testRepliesKeepThreadingHeaders(): void
    {
        $email = $this->parse(<<<'MAIL'
            From: anna@example.com
            To: team@example.org
            Subject: Re: Anfrage
            Message-ID: <reply-1@example.com>
            In-Reply-To: <plain-1@example.com>
            References: <root@example.com>
             <plain-1@example.com>
            Content-Type: text/plain; charset=utf-8

            Danke!
            MAIL);

        $this->assertSame('<plain-1@example.com>', $email->threadingInfo->inReplyTo);
        $this->assertSame(['<root@example.com>', '<plain-1@example.com>'], $email->threadingInfo->references);
        $this->assertTrue($email->threadingInfo->isReply());
    }

    public function testHtmlIsSanitizedAndAttachmentsAreDecoded(): void
    {
        $pdf = base64_encode('%PDF-1.4 test');
        $email = $this->parse(<<<MAIL
            From: eve@example.com
            To: team@example.org
            Subject: Mit Anhang
            Message-ID: <att-1@example.com>
            MIME-Version: 1.0
            Content-Type: multipart/mixed; boundary="b1"

            --b1
            Content-Type: text/html; charset=utf-8

            <p>Siehe <b>Anhang</b></p><script>alert(1)</script>
            --b1
            Content-Type: application/pdf
            Content-Disposition: attachment; filename*=UTF-8''Rechnung%20M%C3%A4rz.pdf
            Content-Transfer-Encoding: base64

            {$pdf}
            --b1
            Content-Type: text/csv; name="../../etc/daten.csv"
            Content-Disposition: attachment; filename="../../etc/daten.csv"

            a;b
            --b1--
            MAIL);

        $this->assertStringContainsString('<b>Anhang</b>', (string) $email->bodyHtml);
        $this->assertStringNotContainsString('script', (string) $email->bodyHtml);

        $this->assertCount(2, $email->attachments);
        $this->assertSame('Rechnung März.pdf', $email->attachments[0]->filename);
        $this->assertSame('application/pdf', $email->attachments[0]->mimeType);
        $this->assertSame('%PDF-1.4 test', $email->attachments[0]->content);
        $this->assertSame(13, $email->attachments[0]->size);
        $this->assertSame('daten.csv', $email->attachments[1]->filename, 'path parts are stripped');
    }

    public function testMissingMessageIdGetsStableFallback(): void
    {
        $raw = "From: a@example.com\r\nTo: team@example.org\r\nSubject: Ohne ID\r\n\r\nText\r\n";

        $first = $this->parser->parseRawEmail($raw)->messageId;
        $second = $this->parser->parseRawEmail($raw)->messageId;

        $this->assertMatchesRegularExpression('/^<[0-9a-f]{40}@no-message-id\.ci-inbox>$/', $first);
        $this->assertSame($first, $second);
    }

    public function testEmptySubjectAndBrokenCharsetDoNotFail(): void
    {
        // Declared UTF-8, but the body is Windows-1252 bytes
        $email = $this->parse("From: a@example.com\nTo: team@example.org\nMessage-ID: <x@y>\nContent-Type: text/plain; charset=utf-8\n\nGr\xFC\xDFe\n");

        $this->assertSame('(Kein Betreff)', $email->subject);
        $this->assertTrue(mb_check_encoding((string) $email->bodyText, 'UTF-8'));
    }

    public function testMessageIdNormalisation(): void
    {
        $this->assertSame('<a@b>', ImapMessage::normalizeMessageId('a@b'));
        $this->assertSame('<a@b>', ImapMessage::normalizeMessageId(' <a@b> '));
        $this->assertNull(ImapMessage::normalizeMessageId(''));
        $this->assertNull(ImapMessage::normalizeMessageId(null));
    }

    public function testEncryptionMapping(): void
    {
        $this->assertSame('ssl', ImapClient::encryptionFor(993, true));
        $this->assertSame('starttls', ImapClient::encryptionFor(143, true));
        $this->assertSame('tcp', ImapClient::encryptionFor(143, false));
    }

    public function testFileMessageHasNoUid(): void
    {
        $message = new ImapMessage(new FileMessage("Subject: x\r\n\r\ny"));
        $this->assertSame('0', $message->getUid());
        $this->assertStringContainsString('Subject: x', $message->getRawHeaders());
    }
}
