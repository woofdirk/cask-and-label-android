<?php

use CodeIgniter\Router\RouteCollection;
use Webweaver\Core\Routes as Core;

/**
 * Everything under /v1 (docs/spec/02-api.md). The core's routes are added explicitly, so this file shows all that
 * the server answers.
 *
 * @var RouteCollection $routes
 */
$routes->group('v1', static function (RouteCollection $routes): void {
    Core::auth($routes);
    Core::apple($routes);
    Core::google($routes);
    Core::account($routes);
    Core::files($routes);
    Core::premium($routes);
    Core::system($routes);

    // 🔜 Cask & Label's own routes (profile, groups, bottles, tastings, releases, scan).
});
