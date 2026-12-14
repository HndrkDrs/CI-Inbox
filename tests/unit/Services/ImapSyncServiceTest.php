<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Models\Email;
use CiInbox\App\Models\ImapAccount;
use CiInbox\App\Models\Thread;
use CiInbox\App\Repositories\EloquentEmailRepository;
use CiInbox\App\Repositories\ImapAccountRepository;
use CiInbox\App\Repositories\LabelRepository;
use CiInbox\App\Repositories\ThreadRepository;
use CiInbox\App\Services\AttachmentStorage;
use CiInbox\App\Services\BlockedSenderService;
use CiInbox\App\Services\ImapSyncService;
use CiInbox\Modules\Encryption\EncryptionInterface;
use CiInbox\Modules\Imap\ImapClientInterface;
use CiInbox\Modules\Imap\ImapMessage;
use CiInbox\Modules\Imap\ImapMessageInterface;
use CiInbox\Modules\Imap\Manager\ThreadManager;
use CiInbox\Modules\Imap\Parser\EmailParser;
use CiInbox\Modules\Logger\LoggerService;
use DirectoryTree\ImapEngine\FileMessage;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * Import logic of ImapSyncService against a fake IMAP mailbox and an
 * in-memory SQLite DB: threading, de-duplication, error isolation, batches.
 */
final class ImapSyncServiceTest extends TestCase
{
    private FakeImapClient $imap;
    private ImapSyncService $service;
    private int $accountId;
    private string $attachmentDir;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('imap_accounts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('email');
            $t->string('imap_host');
            $t->integer('imap_port');
            $t->string('imap_username');
            $t->text('imap_password_encrypted');
            $t->string('imap_encryption')->default('ssl');
            $t->string('inbox_folder')->default('INBOX');
            $t->boolean('validate_cert')->default(true);
            $t->boolean('is_shared')->default(false);
            $t->boolean('is_default')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_sync_at')->nullable();
            $t->text('last_error')->nullable();
            $t->unsignedInteger('sync_count')->default(0);
            $t->timestamps();
        });
        $schema->create('blocked_senders', function ($t) {
            $t->increments('id');
            $t->string('pattern')->unique();
            $t->string('reason')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('blocked_count')->default(0);
            $t->timestamp('last_blocked_at')->nullable();
            $t->timestamps();
        });
        $schema->create('threads', function ($t) {
            $t->id();
            $t->unsignedBigInteger('imap_account_id')->nullable();
            $t->string('subject', 500)->nullable();
            $t->string('sender_name')->nullable();
            $t->string('sender_email')->nullable();
            $t->text('participants')->nullable();
            $t->text('preview')->nullable();
            $t->string('status')->default('open');
            $t->timestamp('last_message_at')->nullable();
            $t->integer('message_count')->default(0);
            $t->boolean('has_attachments')->default(false);
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('awaiting_reply_since')->nullable();
            $t->timestamps();
        });
        $schema->create('emails', function ($t) {
            $t->id();
            $t->unsignedBigInteger('thread_id')->nullable();
            $t->unsignedBigInteger('imap_account_id')->nullable();
            $t->string('message_id')->unique();
            $t->string('in_reply_to')->nullable();
            $t->string('from_email');
            $t->string('from_name')->nullable();
            $t->text('to_addresses')->nullable();
            $t->text('cc_addresses')->nullable();
            $t->string('subject', 500)->nullable();
            $t->text('body_plain')->nullable();
            $t->text('body_html')->nullable();
            $t->boolean('has_attachments')->default(false);
            $t->text('attachment_metadata')->nullable();
            $t->string('direction')->default('incoming');
            $t->boolean('is_read')->default(false);
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
        });
        $schema->create('users', function ($t) {
            $t->id();
            $t->string('email');
            $t->string('name')->nullable();
            $t->timestamps();
        });
        $schema->create('thread_assignments', function ($t) {
            $t->id();
            $t->unsignedBigInteger('thread_id');
            $t->unsignedBigInteger('user_id');
            $t->timestamp('assigned_at')->nullable();
        });
        $schema->create('labels', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('color')->default('#808080');
            $t->boolean('is_system')->default(false);
            $t->timestamps();
        });
        $schema->create('thread_labels', function ($t) {
            $t->id();
            $t->unsignedBigInteger('thread_id');
            $t->unsignedBigInteger('label_id');
            $t->timestamps();
        });

        $logger = new LoggerService(sys_get_temp_dir() . '/ci-inbox-test-logs', 'error');

        $account = ImapAccount::create([
            'email' => 'team@example.org',
            'imap_host' => 'imap.example.org',
            'imap_port' => 993,
            'imap_username' => 'team@example.org',
            'imap_password_encrypted' => 'secret',
            'imap_encryption' => 'ssl',
            'is_active' => true,
            'is_shared' => true,
        ]);
        $this->accountId = $account->id;

        $this->imap = new FakeImapClient();
        $this->service = new ImapSyncService(
            new ImapAccountRepository($logger),
            new EloquentEmailRepository($logger),
            new ThreadRepository($logger),
            new LabelRepository($logger),
            $this->imap,
            new EmailParser($logger),
            new ThreadManager($logger),
            new class implements EncryptionInterface {
                public function encrypt(string $data): string { return $data; }
                public function decrypt(string $encrypted): string { return $encrypted; }
                public function getCipher(): string { return 'none'; }
                public function isKeyValid(): bool { return true; }
            },
            $logger,
            new AttachmentStorage($logger, $this->attachmentDir = sys_get_temp_dir() . '/ci-inbox-att-' . bin2hex(random_bytes(4))),
            null,
            new BlockedSenderService($logger)
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->attachmentDir . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->attachmentDir . '/*') ?: [] as $dir) {
            rmdir($dir);
        }
        @rmdir($this->attachmentDir);
    }

    public function testAttachmentsAreStoredOnDisk(): void
    {
        $raw = "From: eve@example.com\r\nTo: team@example.org\r\nSubject: Anhang\r\nMessage-ID: <att@x>\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n"
            . "--b\r\nContent-Type: text/plain\r\n\r\nSiehe Anhang\r\n"
            . "--b\r\nContent-Type: application/pdf\r\nContent-Disposition: attachment; filename=\"r.pdf\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n" . base64_encode('%PDF-data') . "\r\n--b--\r\n";
        $this->imap->add(1, $raw);

        $this->service->syncAccount($this->accountId);

        $email = Email::where('message_id', '<att@x>')->first();
        $this->assertTrue($email->has_attachments);
        $this->assertSame('r.pdf', $email->attachment_metadata[0]['filename']);
        $this->assertTrue($email->attachment_metadata[0]['stored']);
        $this->assertArrayNotHasKey('content', $email->attachment_metadata[0]);
        $this->assertSame('%PDF-data', file_get_contents($this->attachmentDir . '/' . $email->id . '/0.bin'));
        $this->assertTrue(Thread::find($email->thread_id)->has_attachments);
    }

    private static function mail(string $id, string $subject, string $from = 'anna@example.com', string $extra = '', string $date = 'Sat, 12 Dec 2026 10:00:00 +0000'): string
    {
        return "From: Anna <{$from}>\r\nTo: team@example.org\r\nSubject: {$subject}\r\n"
            . "Message-ID: <{$id}>\r\nDate: {$date}\r\n{$extra}"
            . "Content-Type: text/plain; charset=utf-8\r\n\r\nText von {$id}\r\n";
    }

    public function testBlockedSenderIsNotImportedButMarked(): void
    {
        Capsule::table('blocked_senders')->insert(['pattern' => '@spam.example']);
        $this->imap->add(1, self::mail('s@x', 'Gewinnspiel', 'win@spam.example'));
        $this->imap->add(2, self::mail('ok@x', 'Echte Anfrage'));

        $result = $this->service->syncAccount($this->accountId);

        $this->assertSame(1, $result['processed'], json_encode($result));
        $this->assertSame(['1', '2'], $this->imap->marked, 'blocked mail is marked, not fetched again');
        $this->assertNull(Email::where('message_id', '<s@x>')->first());
        $this->assertSame(1, (int) Capsule::table('blocked_senders')->value('blocked_count'));
    }

    public function testImportsMailsIntoThreadsAndMarksThem(): void
    {
        $this->imap->add(1, self::mail('a@x', 'Anfrage Raumbuchung'));
        $this->imap->add(2, self::mail('b@x', 'Re: Anfrage Raumbuchung', 'anna@example.com', "In-Reply-To: <a@x>\r\n", 'Sat, 12 Dec 2026 11:00:00 +0000'));
        $this->imap->add(3, self::mail('c@x', 'Ganz anderes Thema', 'bob@example.com'));

        $result = $this->service->syncAccount($this->accountId);

        $this->assertSame([], $result['errors'], json_encode($result));
        $this->assertSame(3, $result['processed']);
        $this->assertSame([], $result['errors']);
        $this->assertSame(['1', '2', '3'], $this->imap->marked);

        $this->assertSame(2, Thread::count());
        $first = Email::where('message_id', '<a@x>')->first();
        $reply = Email::where('message_id', '<b@x>')->first();
        $this->assertSame($first->thread_id, $reply->thread_id);
        $this->assertSame('<a@x>', $reply->in_reply_to);
        $this->assertSame([['email' => 'team@example.org', 'name' => '']], $reply->to_addresses);

        $thread = Thread::find($first->thread_id);
        $this->assertSame(2, $thread->message_count);
        $this->assertSame('anna@example.com', $thread->sender_email);
        $this->assertSame('Anna', $thread->sender_name);
        $this->assertSame('Text von b@x', $thread->preview);
        // The team mailbox itself is not listed as participant
        $this->assertSame(['anna@example.com'], $thread->participants);
        $this->assertSame('2026-12-12 11:00:00', $thread->last_message_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));

        $account = ImapAccount::find($this->accountId);
        $this->assertNull($account->last_error);
        $this->assertSame(1, $account->sync_count);
    }

    public function testSameSubjectInTwoTeamMailboxesStaysApart(): void
    {
        $kasse = ImapAccount::create([
            'email' => 'kasse@example.org', 'imap_host' => 'imap.example.org', 'imap_port' => 993,
            'imap_username' => 'kasse@example.org', 'imap_password_encrypted' => 'secret',
            'imap_encryption' => 'ssl', 'is_active' => true, 'is_shared' => true,
        ]);

        $this->imap->add(1, self::mail('a@x', 'Frage zur Anmeldung'));
        $this->service->syncAccount($this->accountId);
        $this->imap->add(2, self::mail('b@x', 'Frage zur Anmeldung', 'bob@example.com'));
        $this->service->syncAccount($kasse->id);

        $a = Thread::find(Email::where('message_id', '<a@x>')->value('thread_id'));
        $b = Thread::find(Email::where('message_id', '<b@x>')->value('thread_id'));
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame($this->accountId, $a->imap_account_id);
        $this->assertSame($kasse->id, $b->imap_account_id);
    }

    public function testPersonalAccountsAreNeverImported(): void
    {
        $personal = ImapAccount::create([
            'email' => 'anna@example.org',
            'imap_host' => 'imap.example.org',
            'imap_port' => 993,
            'imap_username' => 'anna@example.org',
            'imap_password_encrypted' => 'secret',
            'is_active' => true,
            'is_shared' => false,
        ]);
        $this->imap->add(1, self::mail('private@x', 'Privat'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Only the shared inbox account');
        try {
            $this->service->syncAccount($personal->id);
        } finally {
            $this->assertSame(0, Email::count());
        }
    }

    public function testReplyToOutgoingMailFindsThreadEvenWithOtherSubject(): void
    {
        $thread = Thread::create(['subject' => 'Rückfrage', 'status' => 'closed', 'participants' => []]);
        Email::create([
            'thread_id' => $thread->id,
            'message_id' => '<out-1@example.org>',
            'from_email' => 'team@example.org',
            'subject' => 'Rückfrage',
            'direction' => 'outgoing',
            'sent_at' => '2026-12-01 10:00:00',
        ]);

        $this->imap->add(7, self::mail('in-7@x', 'Antwort', 'kunde@example.net', "References: <older@x> <out-1@example.org>\r\n"));
        $this->service->syncAccount($this->accountId);

        $this->assertSame($thread->id, Email::where('message_id', '<in-7@x>')->value('thread_id'));
    }

    public function testSubjectFallbackDoesNotMergeDifferentSubjects(): void
    {
        $this->imap->add(1, self::mail('a@x', 'Test'));
        $this->imap->add(2, self::mail('b@x', 'Test 2'));
        $this->imap->add(3, self::mail('c@x', 'AW: Re: Test 2'));

        $this->service->syncAccount($this->accountId);

        $this->assertSame(2, Thread::count(), '"Test" stays alone, "AW: Re: Test 2" joins "Test 2"');
        $this->assertSame(
            Email::where('message_id', '<b@x>')->value('thread_id'),
            Email::where('message_id', '<c@x>')->value('thread_id')
        );
    }

    public function testExistingMailsAreSkippedButMarked(): void
    {
        $this->imap->add(1, self::mail('a@x', 'Erste'));
        $this->service->syncAccount($this->accountId);

        // Keyword lost on the server (e.g. other client): no duplicate
        $this->imap->marked = [];
        $result = $this->service->syncAccount($this->accountId);

        $this->assertSame(0, $result['processed']);
        $this->assertSame(1, Email::count());
        $this->assertSame(['1'], $this->imap->marked);
    }

    public function testBrokenMailDoesNotStopTheOthers(): void
    {
        $this->imap->add(1, self::mail('a@x', 'Gut'));
        $this->imap->add(2, self::mail('dup@x', 'Kaputt'));
        $this->imap->add(3, self::mail('c@x', 'Auch gut'));
        $this->imap->failOn = '2';

        $result = $this->service->syncAccount($this->accountId);

        $this->assertSame(2, $result['processed']);
        $this->assertCount(1, $result['errors']);
        $this->assertSame('2', $result['errors'][0]['uid']);
        $this->assertSame(['1', '3'], $this->imap->marked, 'failed mail stays unmarked for a retry');
    }

    public function testLargeMailboxesAreImportedInBatches(): void
    {
        putenv('IMAP_SYNC_BATCH=2');
        try {
            foreach ([1, 2, 3] as $uid) {
                $this->imap->add($uid, self::mail("m{$uid}@x", "Mail {$uid} mit Text"));
            }

            $first = $this->service->syncAccount($this->accountId);
            $second = $this->service->syncAccount($this->accountId);
        } finally {
            putenv('IMAP_SYNC_BATCH');
        }

        $this->assertSame(2, $first['processed']);
        $this->assertSame(1, $first['remaining']);
        $this->assertSame(1, $second['processed']);
        $this->assertSame(0, $second['remaining']);
        $this->assertSame(3, Email::count());
    }
}

/**
 * In-memory IMAP INBOX. Messages are raw RFC 822 strings.
 */
final class FakeImapClient implements ImapClientInterface
{
    /** @var array<string, string> uid => raw mail */
    private array $mails = [];

    /** @var string[] UIDs that carry the CI-Synced keyword */
    public array $marked = [];

    /** UID whose processing throws (simulates a broken mail) */
    public ?string $failOn = null;

    public function add(int $uid, string $raw): void
    {
        $this->mails[(string) $uid] = $raw;
    }

    public function connect(string $host, int $port, string $username, string $password, bool $ssl = true, bool $validateCert = true, string $authentication = 'plain'): bool { $this->lastAuth = [$password, $authentication]; return true; }
    /** @var array{0: string, 1: string}|null */
    public ?array $lastAuth = null;
    public function findSentFolder(): ?string { return null; }
    public function appendMessage(string $folder, string $rawMessage, array $flags = ['\\Seen']): bool { return true; }
    public function disconnect(): void {}
    public function isConnected(): bool { return true; }
    public function getFolders(): array { return ['INBOX']; }
    public function selectFolder(string $folder): void {}
    public function getCurrentFolder(): ?string { return 'INBOX'; }
    public function getMessageCount(): int { return count($this->mails); }

    public function getMessages(int $limit = 100, bool $unreadOnly = false): array
    {
        return $this->getMessagesByUids(array_slice(array_reverse(array_keys($this->mails)), 0, $limit));
    }

    public function getMessagesByUids(array $uids): array
    {
        $result = [];
        foreach ($uids as $uid) {
            if (isset($this->mails[(string) $uid])) {
                $result[] = $this->getMessage((string) $uid);
            }
        }
        return $result;
    }

    public function getMessage(string $uid): ImapMessageInterface
    {
        $failOn = $this->failOn;

        return new class(new FileMessage($this->mails[$uid]), $uid, $failOn) extends ImapMessage {
            public function __construct(FileMessage $message, private string $uid, private ?string $failOn)
            {
                parent::__construct($message);
            }
            public function getUid(): string { return $this->uid; }
            public function getBodyText(): string
            {
                if ($this->uid === $this->failOn) {
                    throw new \TypeError('broken mail');
                }
                return parent::getBodyText();
            }
        };
    }

    public function moveMessage(string $uid, string $targetFolder): bool { return true; }
    public function deleteMessage(string $uid): bool { return true; }
    public function markAsRead(string $uid): bool { return true; }
    public function markAsUnread(string $uid): bool { return true; }
    public function getLastError(): ?string { return null; }

    public function search(string $criteria): array
    {
        $uids = array_map('strval', array_keys($this->mails));
        if (str_starts_with($criteria, 'UNKEYWORD')) {
            $uids = array_values(array_diff($uids, $this->marked));
        }
        sort($uids);
        return $uids;
    }

    public function addKeyword(string $uid, string $keyword): bool
    {
        return $this->addKeywordToMany([$uid], $keyword);
    }

    public function addKeywordToMany(array $uids, string $keyword): bool
    {
        foreach ($uids as $uid) {
            $this->marked[] = (string) $uid;
        }
        $this->marked = array_values(array_unique($this->marked));
        sort($this->marked);
        return true;
    }

    public function removeKeyword(string $uid, string $keyword): bool { return true; }
    public function getKeywords(string $uid): array { return in_array($uid, $this->marked, true) ? ['CI-Synced'] : []; }
}
