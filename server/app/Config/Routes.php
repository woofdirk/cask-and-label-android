<?php

use CodeIgniter\Router\RouteCollection;
use Webweaver\Core\Routes as Core;

/**
 * Everything under /v1 (docs/spec/02-api.md). The core's routes are added explicitly, so this file shows all that
 * the server answers. Limits per account (after bearerAuth), per route rather than per id (shared buckets).
 *
 * @var RouteCollection $routes
 */
$routes->group('v1', static function (RouteCollection $routes): void {
    Core::auth($routes);
    Core::apple($routes);
    Core::google($routes);
    Core::account($routes);
    Core::files($routes);
    Core::premium($routes, '\App\Controllers\PremiumController');
    Core::system($routes);

    // Account and profile (§3). GET /me also before the address is confirmed, so the app can show it.
    $routes->get('me', 'MeController::show', ['filter' => ['bearerAuth', 'throttle:60,60']]);
    $routes->put('me/profile', 'MeController::putProfile', ['filter' => ['bearerAuth', 'verified', 'throttle:20,60']]);
    // GDPR copy: only signed in, like DELETE /account (no confirmed address or profile needed).
    $routes->get('account/export', 'MeController::export', ['filter' => ['bearerAuth', 'throttle:5,60,export']]);

    // The update check, public (R-REL-1): 60 per minute per address.
    $routes->get('releases/(:segment)', 'ReleasesController::show/$1', ['filter' => 'throttle:60,60,releases']);

    // Data routes: signed in, confirmed address, a profile.
    $routes->group('', ['filter' => ['bearerAuth', 'verified', 'profile']], static function (RouteCollection $routes): void {
        // Groups (§4).
        $routes->get('groups', 'GroupsController::index', ['filter' => 'throttle:60,60']);
        $routes->post('groups', 'GroupsController::create', ['filter' => 'throttle:10,60']);
        $routes->get('groups/(:segment)/snapshot', 'GroupsController::snapshot/$1', ['filter' => 'throttle:60,60,snapshots']);
        $routes->get('groups/(:segment)/invites', 'GroupsController::invites/$1', ['filter' => 'throttle:60,60,invites-read']);
        $routes->post('groups/(:segment)/invites', 'GroupsController::createInvite/$1', ['filter' => 'throttle:20,60,invites-create']);
        $routes->delete('groups/(:segment)/invites/(:segment)', 'GroupsController::revokeInvite/$1/$2', ['filter' => 'throttle:20,60,invites-revoke']);
        $routes->post('invites/accept', 'GroupsController::accept', ['filter' => [
            'throttle:10,60,invites-accept-minute', 'throttle:30,3600,invites-accept-hour', 'ipThrottle:30,3600,invites-accept',
        ]]);
        $routes->post('groups/(:segment)/leave', 'GroupsController::leave/$1', ['filter' => 'throttle:10,60,groups-leave']);
        $routes->post('groups/(:segment)/evening/start', 'GroupsController::startEvening/$1', ['filter' => 'throttle:10,60,evening']);
        $routes->post('groups/(:segment)/evening/stop', 'GroupsController::stopEvening/$1', ['filter' => 'throttle:10,60,evening']);
        $routes->put('me/free-group', 'MeController::freeGroup', ['filter' => 'throttle:10,60']);
        $routes->get('me/data', 'MeController::data', ['filter' => 'throttle:60,60,me-data']);
        $routes->get('me/changes', 'MeController::changes', ['filter' => 'throttle:60,60,me-changes']);

        // Bottles (§5). Writes of the phone's queue share one limit.
        $routes->get('bottles', 'BottlesController::search', ['filter' => 'throttle:30,60,bottles-search']);
        $routes->get('bottles/(:segment)', 'BottlesController::show/$1', ['filter' => 'throttle:120,60,bottles-read']);
        $routes->put('bottles/(:segment)', 'BottlesController::put/$1', ['filter' => 'throttle:120,60,writes']);
        $routes->delete('bottles/(:segment)', 'BottlesController::delete/$1', ['filter' => 'throttle:120,60,writes']);
        $routes->put('bottles/(:segment)/holders/me', 'BottlesController::holdMe/$1', ['filter' => 'throttle:120,60,writes']);
        $routes->delete('bottles/(:segment)/holders/me', 'BottlesController::unholdMe/$1', ['filter' => 'throttle:120,60,writes']);
        $routes->put('bottles/(:segment)/label/file', 'BottlesController::labelFile/$1', ['filter' => 'throttle:30,60,uploads']);
        $routes->put('bottles/(:segment)/photos/(:segment)/file', 'BottlesController::photoFile/$1/$2', ['filter' => 'throttle:30,60,uploads']);

        // The AI label scan (§8).
        $routes->post('scan', 'ScanController::scan', ['filter' => 'throttle:10,60,scan']);

        // Tastings (§6).
        $routes->put('tastings/(:segment)', 'TastingsController::put/$1', ['filter' => 'throttle:120,60,writes']);
        $routes->delete('tastings/(:segment)', 'TastingsController::delete/$1', ['filter' => 'throttle:120,60,writes']);
    });

});
