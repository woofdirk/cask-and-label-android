<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;
use Tests\Support\Rows;
use Webweaver\Core\Libraries\Uuid;

/** `GET /me`, `PUT /me/profile` and the profile_required gate (02-api.md §3; R-PRO-2, R-PRO-3). */
final class ProfileTest extends ApiTestCase
{
    public function testMeBeforeTheProfile(): void
    {
        $user = Rows::user();

        $body = $this->expect($this->api('GET', 'me', [], $this->tokenFor($user)), 200);

        $this->assertNull($body['profile']);
        $this->assertTrue($body['user']['verified']);
        $this->assertSame('free', $body['premium']['status']);
        $this->assertNull($body['premium']['freeGroupId']);
        $this->assertFalse($body['premium']['canChooseFreeGroup']);
        $this->assertSame(30, $body['premium']['aiScansLeftToday']);
    }

    public function testNoTokenNoAnswer(): void
    {
        $this->expect($this->api('GET', 'me'), 401);
        $this->expect($this->api('PUT', 'me/profile', ['displayName' => 'X']), 401);
        $this->expect($this->api('GET', 'groups'), 401);
    }

    public function testDataRoutesNeedTheProfile(): void
    {
        $token = $this->tokenFor(Rows::user());

        $this->assertSame('profile_required', $this->expect($this->api('GET', 'groups', [], $token), 403)['error']);
        $this->assertSame('profile_required', $this->expect($this->api('POST', 'groups', ['name' => 'A'], $token), 403)['error']);
    }

    /** Email accounts confirm their address first (02-api.md §2); /me still answers. */
    public function testUnconfirmedAddress(): void
    {
        $user = Rows::user();
        db_connect()->table('users')->where('id', $user)->update(['email' => 'new@test.local', 'email_verified_at' => null]);
        $token = $this->tokenFor($user);

        $this->expect($this->api('GET', 'me', [], $token), 200);
        $this->assertSame('verify_required', $this->expect($this->api('PUT', 'me/profile', ['displayName' => 'Nieuw', 'adultConfirmedAt' => '2026-11-30T10:00:00.000Z'], $token), 403)['error']);
    }

    /** R-PRO-2, R-PRO-3: made once with the 18+ time, then only the name changes. */
    public function testCreateThenChange(): void
    {
        $token = $this->tokenFor(Rows::user());

        $body = $this->expect($this->api('PUT', 'me/profile', ['displayName' => '  Erik  ', 'adultConfirmedAt' => '2026-11-30T10:00:00.123Z'], $token), 200);
        $this->assertSame(['displayName' => 'Erik', 'adultConfirmedAt' => '2026-11-30T10:00:00.123Z'], $body['profile']);

        $body = $this->expect($this->api('PUT', 'me/profile', ['displayName' => 'Erik 🥃', 'adultConfirmedAt' => '2020-01-01T00:00:00.000Z'], $token), 200);
        $this->assertSame(['displayName' => 'Erik 🥃', 'adultConfirmedAt' => '2026-11-30T10:00:00.123Z'], $body['profile']);

        $this->expect($this->api('GET', 'groups', [], $token), 200);
    }

    public function testInvalidProfiles(): void
    {
        $token = $this->tokenFor(Rows::user());

        $this->assertArrayHasKey('adultConfirmedAt', $this->expect($this->api('PUT', 'me/profile', ['displayName' => 'Erik'], $token), 422)['fields']);
        $this->assertArrayHasKey('displayName', $this->expect($this->api('PUT', 'me/profile', ['displayName' => '   ', 'adultConfirmedAt' => '2026-11-30T10:00:00Z'], $token), 422)['fields']);
        $this->assertArrayHasKey('displayName', $this->expect($this->api('PUT', 'me/profile', ['displayName' => str_repeat('é', 41), 'adultConfirmedAt' => '2026-11-30T10:00:00Z'], $token), 422)['fields']);
        $this->assertArrayHasKey('displayName', $this->expect($this->api('PUT', 'me/profile', ['displayName' => 42, 'adultConfirmedAt' => '2026-11-30T10:00:00Z'], $token), 422)['fields']);
        $this->assertArrayHasKey('adultConfirmedAt', $this->expect($this->api('PUT', 'me/profile', ['displayName' => 'Erik', 'adultConfirmedAt' => 'gisteren'], $token), 422)['fields']);

        $this->expect($this->api('PUT', 'me/profile', ['displayName' => str_repeat('é', 40), 'adultConfirmedAt' => '2026-11-30T10:00:00Z'], $token), 200);
    }

    /** Error messages in the asked language. */
    public function testDutchMessages(): void
    {
        $token = $this->tokenFor(Rows::user());

        $body = $this->expect($this->api('GET', 'groups', [], $token, ['Accept-Language' => 'nl-BE']), 403);
        $this->assertSame('Maak eerst je profiel aan.', $body['message']);
    }

    public function testNoNumbersLeaveTheServer(): void
    {
        $user = Rows::user('Erik');
        $body = $this->expect($this->api('GET', 'me', [], $this->tokenFor($user)), 200);

        $this->assertTrue(Uuid::isValid($body['user']['id']));
        $this->assertStringNotContainsString('"id":' . $user, json_encode($body));
    }
}
