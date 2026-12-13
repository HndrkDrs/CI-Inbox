<?php

declare(strict_types=1);

namespace CiInbox\Tests\Unit;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Interfaces\RouteInterface;

/**
 * Loads src/routes/*.php into a bare Slim app (no database) and checks
 * that every route points to an existing controller method and that no
 * method + path combination is registered twice.
 */
final class RoutesTest extends TestCase
{
    /** @return RouteInterface[] */
    private static function routes(): array
    {
        $app = AppFactory::create(null, new Container());
        (require __DIR__ . '/../../src/routes/api.php')($app);
        (require __DIR__ . '/../../src/routes/web.php')($app);
        $app->group('/webcron', require __DIR__ . '/../../src/routes/webcron.php');

        return $app->getRouteCollector()->getRoutes();
    }

    public function testRouteTableIsNotEmpty(): void
    {
        $this->assertGreaterThan(100, count(self::routes()));
    }

    public function testEveryControllerMethodExists(): void
    {
        foreach (self::routes() as $route) {
            $callable = $route->getCallable();
            if (!is_array($callable)) {
                continue; // closure
            }
            [$class, $method] = $callable;
            $label = implode('|', $route->getMethods()) . ' ' . $route->getPattern();

            $this->assertTrue(class_exists($class), "{$label}: class {$class} not found");
            $this->assertTrue(method_exists($class, $method), "{$label}: {$class}::{$method}() not found");
        }
    }

    public function testNoDuplicateRoutes(): void
    {
        $seen = [];
        foreach (self::routes() as $route) {
            foreach ($route->getMethods() as $method) {
                $key = $method . ' ' . $route->getPattern();
                $this->assertArrayNotHasKey($key, $seen, "Duplicate route {$key}");
                $seen[$key] = true;
            }
        }
    }

    public function testAdminApiIsProtected(): void
    {
        foreach (self::routes() as $route) {
            if (!str_starts_with($route->getPattern(), '/api/admin')) {
                continue;
            }
            $middleware = array_map(
                fn ($m) => is_object($m) ? get_class($m) : (string) $m,
                $this->groupMiddleware($route)
            );
            $this->assertContains(
                \CiInbox\App\Middleware\AdminMiddleware::class,
                $middleware,
                $route->getPattern() . ' has no AdminMiddleware'
            );
        }
    }

    /** Middleware added to the route's groups (api.php adds it per group) */
    private function groupMiddleware(RouteInterface $route): array
    {
        $items = [];
        $groups = (new \ReflectionProperty($route, 'groups'))->getValue($route);
        foreach ($groups as $group) {
            $items = array_merge($items, (new \ReflectionProperty($group, 'middleware'))->getValue($group));
        }
        return $items;
    }
}
