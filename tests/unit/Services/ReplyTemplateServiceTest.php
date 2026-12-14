<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Services;

use CiInbox\App\Services\ReplyTemplateService;
use CiInbox\Tests\Unit\Support\MigratedDatabase;
use PHPUnit\Framework\TestCase;

/**
 * Team templates are shared, personal ones stay private.
 */
final class ReplyTemplateServiceTest extends TestCase
{
    use MigratedDatabase;

    private int $anna;
    private int $bob;

    protected function setUp(): void
    {
        $this->migrateDatabase();
        $this->anna = $this->makeUser('anna@example.org');
        $this->bob = $this->makeUser('bob@example.org');
    }

    public function testTeamTemplatesAreSharedPersonalArePrivate(): void
    {
        $service = new ReplyTemplateService();
        $team = $service->create(['title' => 'Öffnungszeiten', 'body' => 'Hallo {vorname}, …'], $this->anna);
        $mine = $service->create(['title' => 'Mein Gruß', 'body' => 'Liebe Grüße', 'scope' => 'personal'], $this->anna);

        $this->assertSame(['Öffnungszeiten', 'Mein Gruß'], array_column($service->listFor($this->anna), 'title'));
        $this->assertSame(['Öffnungszeiten'], array_column($service->listFor($this->bob), 'title'));

        // Bob may change the team template, not Anna's personal one
        $this->assertNotNull($service->find($team->id, $this->bob));
        $this->assertNull($service->find($mine->id, $this->bob));

        $service->update($team, ['title' => 'Öffnungszeiten Büro', 'body' => 'Neu'], $this->bob);
        $this->assertSame('Neu', $service->find($team->id, $this->anna)?->body);
        $this->assertSame($this->bob, $service->find($team->id, $this->anna)?->updated_by);
    }

    public function testValidation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ReplyTemplateService())->create(['title' => ' ', 'body' => 'x'], $this->anna);
    }

    public function testEmptyBodyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new ReplyTemplateService())->create(['title' => 'x', 'body' => "  \n"], $this->anna);
    }
}
