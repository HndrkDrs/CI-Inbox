<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit\Core;

use CiInbox\Core\MigrationRunner;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

/**
 * The runner must support all three migration file styles, record what it
 * ran, and never run a recorded migration again.
 */
final class MigrationRunnerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();

        $this->dir = sys_get_temp_dir() . '/ci-migrations-' . bin2hex(random_bytes(4));
        mkdir($this->dir);

        $use = "use Illuminate\\Database\\Capsule\\Manager as Capsule;\n";
        file_put_contents($this->dir . '/001_plain_script.php', "<?php\n{$use}"
            . "echo 'noise';\n"
            . "Capsule::schema()->create('a', fn (\$t) => \$t->id());\n");
        file_put_contents($this->dir . '/002_class.php', "<?php\n{$use}"
            . "return new class { public function up(): void { Capsule::schema()->create('b', fn (\$t) => \$t->id()); } };\n");
        file_put_contents($this->dir . '/003_closure.php', "<?php\n{$use}"
            . "return function () { Capsule::schema()->create('c', fn (\$t) => \$t->id()); };\n");
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*.php'));
        rmdir($this->dir);
    }

    public function testRunsAllStylesInOrderAndRecordsThem(): void
    {
        $runner = new MigrationRunner($this->dir);

        ob_start();
        $ran = $runner->run();
        $output = ob_get_clean();

        $this->assertSame(['001_plain_script.php', '002_class.php', '003_closure.php'], $ran);
        $this->assertSame('', $output, 'migration output must not leak into web responses');
        foreach (['a', 'b', 'c'] as $table) {
            $this->assertTrue(Capsule::schema()->hasTable($table), "table {$table}");
        }
        $this->assertSame(3, Capsule::table('migrations')->where('batch', 1)->count());
        $this->assertSame([], $runner->pending());
    }

    public function testSecondRunOnlyRunsNewFiles(): void
    {
        $runner = new MigrationRunner($this->dir);
        $runner->run();

        file_put_contents($this->dir . '/004_new.php', "<?php\nuse Illuminate\\Database\\Capsule\\Manager as Capsule;\n"
            . "Capsule::schema()->create('d', fn (\$t) => \$t->id());\n");

        $this->assertSame(['004_new.php'], $runner->pending());
        $this->assertSame(['004_new.php'], $runner->run());
        $this->assertSame(2, (int) Capsule::table('migrations')->max('batch'));
        $this->assertSame([], $runner->run());
    }

    public function testFailingMigrationIsNotRecorded(): void
    {
        file_put_contents($this->dir . '/002_class.php', "<?php\nthrow new RuntimeException('boom');\n");
        $runner = new MigrationRunner($this->dir);

        try {
            $runner->run();
            $this->fail('expected exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['002_class.php', '003_closure.php'], $runner->pending());
    }
}
