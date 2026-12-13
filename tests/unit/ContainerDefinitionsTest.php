<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guards src/config/container.php against definitions that resolve an
 * interface to itself (circular dependency at runtime, which broke
 * webcron polling, signatures and system settings).
 */
final class ContainerDefinitionsTest extends TestCase
{
    public function testNoEntryResolvesToItself(): void
    {
        $source = file_get_contents(__DIR__ . '/../../src/config/container.php');
        $pattern = '/\\\\?([\w\\\\]+)::class\s*=>\s*function\s*\(\$container\)\s*\{\s*return\s+\$container->get\(\\\\?([\w\\\\]+)::class\);/';
        preg_match_all($pattern, $source, $matches, PREG_SET_ORDER);

        $this->assertNotEmpty($matches, 'Pattern found no alias definitions; update the test');

        foreach ($matches as $m) {
            $this->assertNotSame(
                ltrim($m[1], '\\'),
                ltrim($m[2], '\\'),
                "Container entry {$m[1]} resolves to itself"
            );
        }
    }
}
