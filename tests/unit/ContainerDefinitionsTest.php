<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit;

use DI\ContainerBuilder;
use DI\Definition\Reference;
use CiInbox\Modules\Smtp\SmtpConfig;
use PHPUnit\Framework\TestCase;

/**
 * Guards src/config/container.php:
 *  - no entry is an alias of itself (circular dependency at runtime, which
 *    once broke webcron polling, signatures and system settings)
 *  - every API controller can be built (catches missing bindings)
 */
final class ContainerDefinitionsTest extends TestCase
{
    private static function definitions(): array
    {
        return require __DIR__ . '/../../src/config/container.php';
    }

    public function testNoEntryResolvesToItself(): void
    {
        $aliases = 0;
        foreach (self::definitions() as $id => $definition) {
            if ($definition instanceof Reference) {
                $aliases++;
                $this->assertNotSame($id, $definition->getTargetEntryName(), "Container entry {$id} resolves to itself");
            }
        }
        $this->assertGreaterThan(0, $aliases);
    }

    public function testEveryControllerCanBeBuilt(): void
    {
        if (!getenv('ENCRYPTION_KEY') && empty($_ENV['ENCRYPTION_KEY'])) {
            $_ENV['ENCRYPTION_KEY'] = bin2hex(random_bytes(32));
        }

        $builder = new ContainerBuilder();
        $builder->addDefinitions(self::definitions());
        // No database in unit tests: replace the entries that query it
        $builder->addDefinitions([
            'database' => null,
            'smtp.config' => fn () => SmtpConfig::fromArray([
                'host' => 'localhost', 'port' => 25, 'username' => '', 'password' => '',
                'encryption' => 'none', 'from_email' => 'test@example.org', 'from_name' => 'Test',
            ]),
        ]);
        $container = $builder->build();

        $files = glob(__DIR__ . '/../../src/app/Controllers/*Controller.php');
        $this->assertNotEmpty($files);

        foreach ($files as $file) {
            $class = 'CiInbox\\App\\Controllers\\' . basename($file, '.php');
            if ((new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $this->assertInstanceOf($class, $container->get($class), "Cannot build {$class}");
        }
    }
}
