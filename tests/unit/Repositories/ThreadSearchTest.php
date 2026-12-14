<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Repositories;

use CiInbox\App\Repositories\ThreadRepository;
use CiInbox\Modules\Logger\LoggerService;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * Search finds words in mail texts and internal notes, not only subjects.
 * (SQLite: LIKE path; MySQL uses the FULLTEXT index for mail texts.)
 */
final class ThreadSearchTest extends TestCase
{
    use MigratedDatabase;

    private ThreadRepository $repo;
    private int $info;
    private int $kasse;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $this->makeUser('admin@example.org', 'admin');
        $this->info = $this->makeMailbox('info@example.org');
        $this->kasse = $this->makeMailbox('kasse@example.org');
        $this->repo = new ThreadRepository(new LoggerService(sys_get_temp_dir() . '/ci-inbox-test-logs', 'error'));

        $a = $this->makeThread('Anfrage Raum', $this->info);
        $b = $this->makeThread('Rechnung', $this->kasse);
        $this->makeThread('Ganz anderes', $this->info);
        $this->mail($a->id, $this->info, 'Können wir den Gemeindesaal am Samstag buchen?');
        $this->mail($b->id, $this->kasse, 'Bitte um Zahlung des Mitgliedsbeitrags.');
        Capsule::table('internal_notes')->insert(['thread_id' => $b->id, 'content' => 'Mahnstufe 2 geprüft', 'type' => 'user']);
        Capsule::table('internal_notes')->insert(['thread_id' => $a->id, 'content' => 'Thread updated: Mahnstufe', 'type' => 'system']);
    }

    private function mail(int $threadId, int $mailboxId, string $body): void
    {
        Capsule::table('emails')->insert([
            'thread_id' => $threadId, 'imap_account_id' => $mailboxId, 'message_id' => uniqid('<m'),
            'subject' => 'x', 'from_email' => 'kunde@example.com', 'body_plain' => $body,
            'direction' => 'incoming', 'sent_at' => '2026-12-01 10:00:00', 'to_addresses' => '[]',
        ]);
    }

    /** @return string[] */
    private function search(string $term, ?array $mailboxIds = null): array
    {
        return $this->repo->getAll(['search' => $term, 'mailbox_ids' => $mailboxIds])->pluck('subject')->all();
    }

    public function testFindsWordsInMailBodyAndUserNotes(): void
    {
        $this->assertSame(['Anfrage Raum'], $this->search('Gemeindesaal'));
        $this->assertSame(['Rechnung'], $this->search('Mahnstufe'), 'system notes are not searched');
        $this->assertSame(['Anfrage Raum', 'Rechnung'], array_values(array_intersect(['Anfrage Raum', 'Rechnung'], $this->search('kunde@example'))));
    }

    public function testRespectsMailboxScopeAndLikeWildcards(): void
    {
        $this->assertSame([], $this->search('Mitgliedsbeitrag', [$this->info]));
        $this->assertSame([], $this->search('%'));
    }
}
