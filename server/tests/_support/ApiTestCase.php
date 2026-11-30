<?php

namespace Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Webweaver\Core\Libraries\Auth\CurrentUser;
use Webweaver\Core\Libraries\Auth\Sessions;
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
        // A fresh response per request, as on the host (the shared one would keep headers like ETag).
        Services::resetSingle('response');
        $this->headers = [];
        $headers += ['Accept-Language' => 'en', 'Content-Type' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $this->withHeaders($headers)->withBodyFormat('json')->call($method, 'v1/' . $path, $body);
    }

    /** A raw JPEG `PUT` (photo files), with its announced SHA-256 (default: the right one). */
    protected function upload(string $path, string $bytes, string $token, ?string $sha256 = null, string $method = 'PUT'): TestResponse
    {
        Services::injectMock('currentUser', new CurrentUser());
        // A fresh response per request, as on the host (the shared one would keep headers like ETag).
        Services::resetSingle('response');
        // The test trait keeps the body format and body between calls: a raw body, then nothing left behind.
        $this->bodyFormat = '';
        try {
            return $this->withHeaders([
                'Accept-Language' => 'en', 'Content-Type' => 'image/jpeg', 'Authorization' => 'Bearer ' . $token,
                'X-Content-SHA256' => $sha256 ?? hash('sha256', $bytes),
            ])->withBody($bytes)->call($method, 'v1/' . $path);
        } finally {
            $this->requestBody = '';
            $this->headers     = [];
        }
    }

    /** A session token for the account [userId], as after signing in. */
    protected function tokenFor(int $userId): string
    {
        return (new Sessions())->issue($userId)['token'];
    }

    /** The trial month for [userId], started [daysAgo] days ago (P-5): Premium while it runs. */
    protected function giveTrial(int $userId, int $daysAgo = 0): void
    {
        db_connect()->table('premium_trials')->insert(['user_id' => $userId, 'started_at' => gmdate('Y-m-d H:i:s', time() - $daysAgo * 86400)]);
    }

    /** Asserts the status of [response] and returns its JSON body. */
    protected function expect(TestResponse $response, int $status): array
    {
        $this->assertSame($status, $response->response()->getStatusCode(), 'answer: ' . substr((string) $response->response()->getBody(), 0, 400));

        $body = json_decode((string) $response->response()->getBody(), true);

        return is_array($body) ? $body : [];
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
