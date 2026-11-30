<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;

/** How the deploy script talks to the server: GET /v1/version and POST /v1/system/migrate. */
final class SystemTest extends ApiTestCase
{
    public function testVersionAnswersWithoutSignIn(): void
    {
        $body = $this->expect($this->api('GET', 'version'), 200);

        $this->assertSame('0.1', $body['server']);
        $this->assertSame('v1', $body['api']);
    }

    public function testMigrateNeedsTheSecret(): void
    {
        $this->expect($this->api('POST', 'system/migrate'), 401);
        $this->expect($this->api('POST', 'system/migrate', [], null, ['X-Migrate-Secret' => 'wrong']), 401);
    }

    public function testMigrateWithTheSecretRunsNothingWhenUpToDate(): void
    {
        $body = $this->expect($this->api('POST', 'system/migrate', [], null, ['X-Migrate-Secret' => 'test-migrate-secret']), 200);

        $this->assertSame([], $body['ran']);
    }

    public function testMigrateRunsTheAppsPendingMigrations(): void
    {
        // Roll the app's migrations back, as on a host that has only the core's, then migrate over HTTP.
        $runner = service('migrations');
        $runner->setNamespace('App');
        $runner->regress(0);
        $this->assertFalse(db_connect()->tableExists('tastings', false));

        $this->expect($this->api('POST', 'system/migrate', [], null, ['X-Migrate-Secret' => 'test-migrate-secret']), 200);

        // Checked in the database: the answer's `ran` reads the history of the `default` group only, and tests run on
        // the `tests` group (on the host it's always `default`).
        $this->assertTrue(db_connect()->tableExists('tastings', false));
        $versions = array_column(db_connect()->table('migrations')->where('namespace', 'App')->orderBy('version')->get()->getResultArray(), 'version');
        $this->assertSame(['2026-11-30-500000', '2026-11-30-510000', '2026-11-30-520000', '2026-11-30-530000'], $versions);
    }
}
