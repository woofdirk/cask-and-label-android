<?php

namespace Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Webweaver\Core\Libraries\Auth\CurrentUser;
use Webweaver\Core\Libraries\Mail\MemoryMailSender;

/**
 * Feature tests against MySQL with the app's own routes (app/Config/Routes.php). All migrations (the core's and the
 * app's) run once per test run, as POST /v1/system/migrate does on the host; each test starts from empty tables.
 */
abstract class ApiTestCase extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    /** All namespaces: the core's tables and the app's. */
    protected $namespace = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyTables();
        MemoryMailSender::$sent = [];
    }

    /** One JSON request, as an app makes it; [token] for the bearer header. */
    protected function api(string $method, string $path, array $body = [], ?string $token = null, array $headers = []): TestResponse
    {
        Services::injectMock('currentUser', new CurrentUser());
        $headers += ['Accept-Language' => 'en', 'Content-Type' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $this->withHeaders($headers)->withBodyFormat('json')->call($method, 'v1/' . $path, $body);
    }

    /** Asserts the status of [response] and returns its JSON body. */
    protected function expect(TestResponse $response, int $status): array
    {
        $response->assertStatus($status);

        return json_decode((string) $response->getJSON(), true) ?? [];
    }

    private function emptyTables(): void
    {
        $db = db_connect();
        $db->query('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->listTables() as $table) {
            if ($table !== 'migrations') {
                $db->table($table)->emptyTable();
            }
        }
        $db->query('SET FOREIGN_KEY_CHECKS = 1');
    }
}
