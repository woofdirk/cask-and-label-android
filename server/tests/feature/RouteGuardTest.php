<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;

/**
 * The route-guard test (docs/spec/01-rights.md principle 7): every route of the app is signed in and has an isolation
 * test in IsolationTest::ROUTES. A new route without one fails here. The core's own routes are tested in the core.
 */
final class RouteGuardTest extends ApiTestCase
{
    /** App routes that are public on purpose (R-REL-1). */
    private const PUBLIC = [];

    public function testEveryAppRouteHasAnIsolationTest(): void
    {
        $routes = $this->appRoutes();
        $this->assertNotSame([], $routes);

        foreach ($routes as $key => $filters) {
            $this->assertArrayHasKey($key, IsolationTest::ROUTES, "$key has no isolation test in IsolationTest::ROUTES");
            $this->assertTrue(method_exists(IsolationTest::class, IsolationTest::ROUTES[$key]), "$key: the test named for it doesn't exist");
            if (! in_array($key, self::PUBLIC, true)) {
                $this->assertContains('bearerAuth', $filters, "$key must be signed in");
            }
        }
    }

    public function testNoStaleEntries(): void
    {
        $this->assertSame([], array_values(array_diff(array_keys(IsolationTest::ROUTES), array_keys($this->appRoutes()))));
    }

    /**
     * The app's own routes as "METHOD path" (ids as `*`) => their filter aliases.
     *
     * @return array<string, list<string>>
     */
    private function appRoutes(): array
    {
        $collection = service('routes')->loadRoutes();
        $out        = [];
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $verb) {
            foreach ($collection->getRoutes($verb) as $from => $to) {
                if (! is_string($to) || ! str_starts_with($from, 'v1/') || ! self::isAppRoute($to)) {
                    continue;
                }
                $key     = $verb . ' ' . str_replace('([^/]+)', '*', substr($from, 3));
                $filters = array_map(static fn (string $f) => explode(':', $f)[0], (array) ($collection->getRoutesOptions($from, $verb)['filter'] ?? []));
                $out[$key] = $filters;
            }
        }

        return $out;
    }

    /** The app's controllers, except the core's Premium routes on the app's subclass (tested in the core). */
    private static function isAppRoute(string $handler): bool
    {
        $handler = ltrim($handler, '\\');

        return str_starts_with($handler, 'App\\Controllers\\') && ! str_starts_with($handler, 'App\\Controllers\\PremiumController::');
    }
}
