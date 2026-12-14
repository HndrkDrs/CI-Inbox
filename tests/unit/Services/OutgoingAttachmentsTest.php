<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Services\AttachmentStorage;
use CiInbox\App\Services\OutgoingAttachments;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\UploadedFile;

class OutgoingAttachmentsTest extends TestCase
{
    private string $dir;
    private ?string $oldMax;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ci-outgoing-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src', 0777, true);
        $this->oldMax = $_ENV['ATTACHMENT_MAX_MB'] ?? null;
        $_ENV['ATTACHMENT_MAX_MB'] = '0.001'; // ~1 KB
    }

    protected function tearDown(): void
    {
        if ($this->oldMax === null) {
            unset($_ENV['ATTACHMENT_MAX_MB']);
        } else {
            $_ENV['ATTACHMENT_MAX_MB'] = $this->oldMax;
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function files(): OutgoingAttachments
    {
        return new OutgoingAttachments(
            new AttachmentStorage(new NullLogger(), $this->dir . '/store'),
            $this->dir . '/tmp'
        );
    }

    private function upload(string $name, string $content, int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $path = $this->dir . '/src/' . bin2hex(random_bytes(4));
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, 'text/plain', strlen($content), $error);
    }

    public function testAcceptsAndStoresFiles(): void
    {
        $files = $this->files();
        $accepted = $files->accept([$this->upload('../../etc/Rechnung.txt', 'hallo')]);

        $this->assertCount(1, $accepted);
        $this->assertSame('Rechnung.txt', $accepted[0]['name']);
        $this->assertFileExists($accepted[0]['path']);
        $this->assertSame([['path' => $accepted[0]['path'], 'name' => 'Rechnung.txt']], $files->forMessage());

        $meta = $files->storeFor(42);
        $this->assertTrue($meta[0]['stored']);
        $this->assertSame(5, $meta[0]['size']);

        $files->cleanup();
        $this->assertFileDoesNotExist($accepted[0]['path']);
        $this->assertTrue($files->isEmpty());
    }

    public function testRejectsTooLargeInTotal(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->files()->accept([
            $this->upload('a.txt', str_repeat('a', 700)),
            $this->upload('b.txt', str_repeat('b', 700)),
        ]);
    }

    public function testSkipsEmptyFieldAndRejectsFailedUpload(): void
    {
        $files = $this->files();
        $this->assertSame([], $files->accept([$this->upload('', '', UPLOAD_ERR_NO_FILE)]));

        $this->expectException(\InvalidArgumentException::class);
        $files->accept([$this->upload('x.txt', 'x', UPLOAD_ERR_INI_SIZE)]);
    }

    public function testCleanName(): void
    {
        $this->assertSame('evil.pdf', OutgoingAttachments::cleanName('C:\\temp\\evil.pdf'));
        $this->assertSame('ab.txt', OutgoingAttachments::cleanName("a\"\x01b.txt"));
        $this->assertSame('anhang', OutgoingAttachments::cleanName('  '));
    }
}
