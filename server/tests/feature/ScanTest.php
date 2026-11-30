<?php

namespace Tests\Feature;

use App\Libraries\Scan\ClaudeLabelReader;
use App\Libraries\Scan\ScanFailure;
use Config\Services;
use Tests\Support\ApiTestCase;
use Tests\Support\FakeLabelReader;
use Tests\Support\Rows;
use Tests\Support\TestJpeg;

/** `POST /scan` (02-api.md §8; P-4). Claude itself is never called: a fake reader stands in. */
final class ScanTest extends ApiTestCase
{
    private int $user;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user  = Rows::user('Erik');
        $this->token = $this->tokenFor($this->user);
    }

    protected function tearDown(): void
    {
        Services::resetSingle('labelReader');
        parent::tearDown();
    }

    public function testScanReturnsTheReadFields(): void
    {
        $this->giveTrial($this->user);
        $reader = $this->reader([
            'name'      => ['value' => ' Lasanta ', 'confidence' => 0.95],
            'brand'     => ['value' => 'Glenmorangie', 'confidence' => 1.2],
            'ageYears'  => ['value' => 12, 'confidence' => 0.9],
            'abv'       => ['value' => 43.0, 'confidence' => 0.8],
            'caskTypes' => ['value' => ['Sherry Cask'], 'confidence' => 0.7],
            'vintage'   => ['value' => null, 'confidence' => 0],
            'country'   => ['value' => '', 'confidence' => 0.1],
        ]);

        $body = $this->expect($this->scan(TestJpeg::bytes()), 200);

        $this->assertSame(['name' => 'Lasanta', 'brand' => 'Glenmorangie', 'ageYears' => 12, 'abv' => 43, 'caskTypes' => ['Sherry Cask']], $body['result']);
        $this->assertSame(1, $body['confidence']['brand'], 'clamped to 1');
        $this->assertArrayNotHasKey('vintage', $body['confidence']);
        $this->assertSame([TestJpeg::bytes()], $reader->photos);
        $this->assertSame(29, $this->expect($this->api('GET', 'me', [], $this->token), 200)['premium']['aiScansLeftToday']);
    }

    /** What doesn't pass the bottle's own checks is left out, not passed on. */
    public function testImpossibleValuesAreLeftOut(): void
    {
        $this->giveTrial($this->user);
        $this->reader([
            'name'     => ['value' => 'Lasanta', 'confidence' => 0.9],
            'ageYears' => ['value' => 140, 'confidence' => 0.9],
            'abv'      => ['value' => 43.25, 'confidence' => 0.9],
            'features' => ['value' => [str_repeat('x', 61)], 'confidence' => 0.9],
        ]);

        $this->assertSame(['name' => 'Lasanta'], $this->expect($this->scan(TestJpeg::bytes()), 200)['result']);
    }

    /** P-4: Premium or the trial only. */
    public function testNeedsPremium(): void
    {
        $reader = $this->reader([]);

        $this->assertSame('premium_required', $this->expect($this->scan(TestJpeg::bytes()), 403)['error']);
        $this->assertSame([], $reader->photos, 'nothing sent to the AI');
    }

    /** P-4: 30 a day, then 429 with Retry-After until midnight in Brussels. */
    public function testDailyLimit(): void
    {
        $this->giveTrial($this->user);
        $this->reader(['name' => ['value' => 'X', 'confidence' => 1]]);
        config('CaskAndLabel')->aiScansPerDay = 2;
        try {
            $this->expect($this->scan(TestJpeg::bytes()), 200);
            $this->expect($this->scan(TestJpeg::bytes()), 200);
            $limited = $this->scan(TestJpeg::bytes());
        } finally {
            config('CaskAndLabel')->aiScansPerDay = 30;
        }

        $this->assertSame('scan_limit', $this->expect($limited, 429)['error']);
        $retry = (int) $limited->response()->getHeaderLine('Retry-After');
        $this->assertGreaterThan(0, $retry);
        $this->assertLessThanOrEqual(25 * 3600, $retry);
    }

    /** A scan that didn't run doesn't count. */
    public function testTimeoutAndUnavailableDontCount(): void
    {
        $this->giveTrial($this->user);

        $this->reader([], ScanFailure::TIMEOUT);
        $this->assertSame('scan_timeout', $this->expect($this->scan(TestJpeg::bytes()), 504)['error']);
        $this->reader([], ScanFailure::UNAVAILABLE);
        $this->assertSame('scan_unavailable', $this->expect($this->scan(TestJpeg::bytes()), 503)['error']);

        $this->assertSame(30, $this->expect($this->api('GET', 'me', [], $this->token), 200)['premium']['aiScansLeftToday']);
    }

    public function testThePhotoIsChecked(): void
    {
        $this->giveTrial($this->user);
        $reader = $this->reader([]);

        $this->assertSame('invalid_file', $this->expect($this->scan('<?php echo 1;'), 422)['error']);
        $this->assertSame('hash_mismatch', $this->expect($this->upload('scan', TestJpeg::bytes(), $this->token, str_repeat('0', 64), 'POST'), 422)['error']);
        $this->assertSame([], $reader->photos);
    }

    /** The schema Claude answers in: every field, with value and confidence, nothing else allowed. */
    public function testTheSchemaCoversEveryField(): void
    {
        $schema = ClaudeLabelReader::schema();
        $fields = $schema['properties']['fields'];

        $this->assertSame(array_keys(ClaudeLabelReader::FIELDS), $fields['required']);
        $this->assertFalse($fields['additionalProperties']);
        $this->assertSame(['array', 'null'], $fields['properties']['caskTypes']['properties']['value']['type']);
        $this->assertSame(['integer', 'null'], $fields['properties']['ageYears']['properties']['value']['type']);
    }

    private function scan(string $bytes): \CodeIgniter\Test\TestResponse
    {
        return $this->upload('scan', $bytes, $this->token, null, 'POST');
    }

    private function reader(array $fields, ?string $failure = null): FakeLabelReader
    {
        $reader = new FakeLabelReader($fields, $failure);
        Services::injectMock('labelReader', $reader);

        return $reader;
    }

    /**
     * The real reader with a recording HTTP client instead of Guzzle: the request the SDK builds, and how the answer is
     * read. Nothing leaves the machine.
     */
    public function testClaudeRequestAndAnswer(): void
    {
        $answer = ['fields' => array_fill_keys(array_keys(ClaudeLabelReader::FIELDS), ['value' => null, 'confidence' => 0])];
        $answer['fields']['name'] = ['value' => 'Lasanta', 'confidence' => 0.9];
        $http = new class (json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($answer)]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1500, 'output_tokens' => 300],
        ])) implements \Psr\Http\Client\ClientInterface {
            public ?\Psr\Http\Message\RequestInterface $request = null;

            public function __construct(private string $body)
            {
            }

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->request = $request;

                return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], $this->body);
            }
        };
        // As CodeIgniter's .env loader sets it on the host.
        $_ENV['ANTHROPIC_API_KEY'] = $_SERVER['ANTHROPIC_API_KEY'] = 'test-key';
        try {
            $fields = (new ClaudeLabelReader($http))->read(TestJpeg::bytes());
        } finally {
            unset($_ENV['ANTHROPIC_API_KEY'], $_SERVER['ANTHROPIC_API_KEY']);
        }

        $this->assertSame(['value' => 'Lasanta', 'confidence' => 0.9], $fields['name']);
        $request = $http->request;
        $this->assertSame('https://api.anthropic.com/v1/messages', (string) $request->getUri());
        // SDK 1.x sends the API key as a bearer token (API version 2026-10-21).
        $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('low', $body['output_config']['effort']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $image = $body['messages'][0]['content'][0];
        $this->assertSame(['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => base64_encode(TestJpeg::bytes())], $image['source']);
        $this->assertArrayNotHasKey('thinking', $body);
    }
}
