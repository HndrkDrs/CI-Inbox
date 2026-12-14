<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Modules;

use CiInbox\Modules\Imap\Sanitizer\HtmlSanitizer;
use CiInbox\Modules\Logger\LoggerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Incoming mail HTML is shown to every team member, so the sanitizer is
 * the main XSS barrier.
 */
final class HtmlSanitizerTest extends TestCase
{
    private static HtmlSanitizer $sanitizer;

    public static function setUpBeforeClass(): void
    {
        self::$sanitizer = new HtmlSanitizer(new LoggerService(sys_get_temp_dir() . '/ci-inbox-test-logs', 'error'));
    }

    public static function attacks(): array
    {
        return [
            'script tag' => ['<p>Hi</p><script>alert(1)</script>', '<script'],
            'event handler' => ['<img src="x.png" onerror="alert(1)">', 'onerror'],
            'javascript url' => ['<a href="javascript:alert(1)">klick</a>', 'javascript:'],
            'iframe' => ['<iframe src="https://evil.example"></iframe>', '<iframe'],
            'form' => ['<form action="https://evil.example"><input name="pw"></form>', '<form'],
            'style expression' => ['<div style="background:url(javascript:alert(1))">x</div>', 'javascript:'],
        ];
    }

    #[DataProvider('attacks')]
    public function testRemovesDangerousMarkup(string $html, string $forbidden): void
    {
        $this->assertStringNotContainsStringIgnoringCase($forbidden, self::$sanitizer->sanitize($html));
    }

    public function testKeepsNormalFormatting(): void
    {
        $out = self::$sanitizer->sanitize('<p>Hallo <strong>Team</strong>, <a href="https://example.org">Link</a></p>');

        $this->assertStringContainsString('<strong>Team</strong>', $out);
        $this->assertStringContainsString('href="https://example.org"', $out);
    }

    public function testEmptyInput(): void
    {
        $this->assertSame('', self::$sanitizer->sanitize(''));
    }

    public function testEmbeddedImagesSurviveAsMarkerPath(): void
    {
        $out = self::$sanitizer->sanitize('<img src="cid:image001.png@01DA.5678" alt="Logo"><img src=cid:<abc>>');

        $this->assertStringContainsString('src="/inline-cid/image001.png%4001DA.5678"', $out);
        $this->assertStringNotContainsString('cid:', $out);
    }
}
