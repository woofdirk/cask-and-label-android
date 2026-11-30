<?php

namespace Tests\Feature;

use App\Libraries\Erasers\MembershipEraser;
use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Tests\Support\Rows;

/** Groups over HTTP (02-api.md §4; 01-rights.md §5 actions, §6 P-1 to P-3). Isolation is in IsolationTest. */
final class GroupsTest extends ApiTestCase
{
    private Cast $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = Cast::make();
    }

    // ------------------------------------------------------------------ list

    /** R-GRP-1, R-MEM-1: my groups with their members, my role and the evening. */
    public function testListMyGroups(): void
    {
        $body = $this->expect($this->api('GET', 'groups', [], $this->token('bob')), 200);

        $this->assertSame([$this->c->groupA, $this->c->groupB], array_column($body['items'], 'id'));
        $a = $body['items'][0];
        $this->assertSame('Groep A', $a['name']);
        $this->assertSame('member', $a['myRole']);
        $this->assertSame(['Alice', 'Bob'], array_column($a['members'], 'displayName'));
        $this->assertSame(['admin', 'member'], array_column($a['members'], 'role'));
        $this->assertNull($a['tastingStartedAt']);
        $this->assertFalse($a['isFreeGroup'], 'not bob\'s own group');
    }

    public function testListAnswers304WhenUnchanged(): void
    {
        $token    = $this->token('alice');
        $response = $this->api('GET', 'groups', [], $token);
        $etag     = $response->response()->getHeaderLine('ETag');

        $this->assertNotSame('', $etag);
        $this->api('GET', 'groups', [], $token, ['If-None-Match' => $etag])->assertStatus(304);

        $this->api('POST', "groups/{$this->c->groupA}/evening/start", [], $token);
        $this->api('GET', 'groups', [], $token, ['If-None-Match' => $etag])->assertStatus(200);
    }

    // ------------------------------------------------------------------ create (A-GRP-1, P-1)

    public function testCreateAGroup(): void
    {
        $body = $this->expect($this->api('POST', 'groups', ['name' => '  Whisky vrienden '], $this->token('dave')), 201);

        $group = $body['group'];
        $this->assertSame('Whisky vrienden', $group['name']);
        $this->assertSame('admin', $group['myRole']);
        $this->assertSame(['Dave'], array_column($group['members'], 'displayName'));
        $this->assertTrue($group['isFreeGroup']);
    }

    /** P-1: a second own group needs Premium; joining stays free. */
    public function testSecondOwnGroupNeedsPremium(): void
    {
        $this->assertSame('premium_required', $this->expect($this->api('POST', 'groups', ['name' => 'Tweede'], $this->token('alice')), 403)['error']);

        $this->giveTrial($this->c->alice);
        $this->expect($this->api('POST', 'groups', ['name' => 'Tweede'], $this->token('alice')), 201);
    }

    public function testInvalidNames(): void
    {
        $token = $this->token('dave');

        $this->expect($this->api('POST', 'groups', ['name' => ''], $token), 422);
        $this->expect($this->api('POST', 'groups', ['name' => str_repeat('x', 61)], $token), 422);
        $this->expect($this->api('POST', 'groups', [], $token), 422);
    }

    // ------------------------------------------------------------------ invites (A-INV-1, A-INV-2, P-2)

    public function testInviteCodes(): void
    {
        $token = $this->token('carol');

        $invite = $this->expect($this->api('POST', "groups/{$this->c->groupB}/invites", [], $token), 201)['invite'];
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $invite['code']);
        $days = (strtotime($invite['expiresAt']) - strtotime($invite['createdAt'])) / 86400;
        $this->assertEqualsWithDelta(30, $days, 0.01, 'G-6: valid 30 days');

        $items = $this->expect($this->api('GET', "groups/{$this->c->groupB}/invites", [], $token), 200)['items'];
        $this->assertSame([$invite['code']], array_column($items, 'code'));

        $this->api('DELETE', "groups/{$this->c->groupB}/invites/{$invite['id']}", [], $token)->assertStatus(204);
        $this->api('DELETE', "groups/{$this->c->groupB}/invites/{$invite['id']}", [], $token)->assertStatus(204);
        $this->assertSame([], $this->expect($this->api('GET', "groups/{$this->c->groupB}/invites", [], $token), 200)['items']);
    }

    public function testOnlyAdminsInvite(): void
    {
        $code = Rows::invite($this->c->groupB, 'K7MQ2X', $this->c->carol);
        $bob  = $this->token('bob');

        $this->assertSame('not_admin', $this->expect($this->api('POST', "groups/{$this->c->groupB}/invites", [], $bob), 403)['error']);
        $this->assertSame('not_admin', $this->expect($this->api('GET', "groups/{$this->c->groupB}/invites", [], $bob), 403)['error']);
        $this->assertSame('not_admin', $this->expect($this->api('DELETE', "groups/{$this->c->groupB}/invites/{$code}", [], $bob), 403)['error']);
    }

    /** P-2: without Premium, new codes only in the free group (the oldest own one, or the chosen one). */
    public function testInvitingOutsideTheFreeGroupNeedsPremium(): void
    {
        $this->giveTrial($this->c->alice);
        $second = $this->expect($this->api('POST', 'groups', ['name' => 'Tweede'], $this->token('alice')), 201)['group']['id'];
        $this->expect($this->api('POST', "groups/{$second}/invites", [], $this->token('alice')), 201);

        // The trial ends: inviting stays free only in A, the oldest own group.
        db_connect()->table('premium_trials')->where('user_id', $this->c->alice)->update(['started_at' => '2026-01-01 00:00:00']);
        $this->assertSame('premium_required', $this->expect($this->api('POST', "groups/{$second}/invites", [], $this->token('alice')), 403)['error']);
        $this->expect($this->api('POST', "groups/{$this->c->groupA}/invites", [], $this->token('alice')), 201);

        // P-3: she makes the second one her free group, once.
        $premium = $this->expect($this->api('PUT', 'me/free-group', ['groupId' => $second], $this->token('alice')), 200)['premium'];
        $this->assertSame($second, $premium['freeGroupId']);
        $this->assertFalse($premium['canChooseFreeGroup']);
        $this->expect($this->api('POST', "groups/{$second}/invites", [], $this->token('alice')), 201);
        $this->assertSame('premium_required', $this->expect($this->api('POST', "groups/{$this->c->groupA}/invites", [], $this->token('alice')), 403)['error']);

        $this->assertSame('already_chosen', $this->expect($this->api('PUT', 'me/free-group', ['groupId' => $this->c->groupA], $this->token('alice')), 409)['error']);
    }

    /** P-3: only without Premium, only an own group, only with more than one, not the default one. */
    public function testChoosingTheFreeGroupIsLimited(): void
    {
        $alice = $this->token('alice');
        $this->assertSame('not_allowed', $this->expect($this->api('PUT', 'me/free-group', ['groupId' => $this->c->groupA], $alice), 403)['error'], 'only one own group');

        $this->giveTrial($this->c->alice);
        $second = $this->expect($this->api('POST', 'groups', ['name' => 'Tweede'], $alice), 201)['group']['id'];
        $this->assertSame('not_allowed', $this->expect($this->api('PUT', 'me/free-group', ['groupId' => $second], $alice), 403)['error'], 'with Premium');

        db_connect()->table('premium_trials')->where('user_id', $this->c->alice)->update(['started_at' => '2026-01-01 00:00:00']);
        $this->assertTrue($this->expect($this->api('GET', 'me', [], $alice), 200)['premium']['canChooseFreeGroup']);
        $this->assertSame('not_allowed', $this->expect($this->api('PUT', 'me/free-group', ['groupId' => $this->c->groupA], $alice), 403)['error'], 'already the free one');
        $this->assertSame('not_allowed', $this->expect($this->api('PUT', 'me/free-group', ['groupId' => $this->c->groupB], $alice), 403)['error'], 'not hers');
        $this->expect($this->api('PUT', 'me/free-group', ['groupId' => 'nope'], $alice), 422);

        $groups = $this->expect($this->api('GET', 'groups', [], $alice), 200)['items'];
        $this->assertSame([true, false], array_column($groups, 'isFreeGroup'));
    }

    // ------------------------------------------------------------------ joining (A-INV-3)

    public function testJoinWithACode(): void
    {
        Rows::invite($this->c->groupB, 'K7MQ2X', $this->c->carol);
        $dave = $this->token('dave');

        $group = $this->expect($this->api('POST', 'invites/accept', ['code' => ' k7m-q2x '], $dave), 200)['group'];
        $this->assertSame($this->c->groupB, $group['id']);
        $this->assertSame('member', $group['myRole']);
        $this->assertContains('Dave', array_column($group['members'], 'displayName'));

        // Twice changes nothing.
        $this->expect($this->api('POST', 'invites/accept', ['code' => 'K7MQ2X'], $dave), 200);
        $this->assertSame(3, db_connect()->table('group_members')->where('group_id', $this->c->groupB)->countAllResults());
    }

    /** Joining is free, also as the second group, also without Premium. */
    public function testJoiningIsFree(): void
    {
        Rows::invite($this->c->groupB, 'K7MQ2X', $this->c->carol);

        $this->expect($this->api('POST', 'invites/accept', ['code' => 'K7MQ2X'], $this->token('alice')), 200);
    }

    /** Unknown, revoked and expired codes all answer the same. */
    public function testBadCodes(): void
    {
        $revoked = Rows::invite($this->c->groupB, 'RRRRRR', $this->c->carol);
        db_connect()->table('group_invites')->where('id', $revoked)->update(['revoked_at' => Rows::NOW]);
        Rows::invite($this->c->groupB, 'EEEEEE', $this->c->carol, '2026-01-01 00:00:00.000');
        $dave = $this->token('dave');

        foreach (['ZZZZZZ', 'RRRRRR', 'EEEEEE', 'I0O1AA', '', 'K7MQ2'] as $code) {
            $body = $this->expect($this->api('POST', 'invites/accept', ['code' => $code], $dave), 404);
            $this->assertSame('invalid_code', $body['error'], $code);
        }
        $this->assertSame(0, db_connect()->table('group_members')->where('user_id', $this->c->dave)->countAllResults());
    }

    // ------------------------------------------------------------------ leaving (A-GRP-5, A-GRP-6)

    public function testLeaveKeepingTastingsPrivate(): void
    {
        $this->api('POST', "groups/{$this->c->groupB}/leave", ['keepAsPrivate' => true], $this->token('bob'))->assertStatus(204);

        $t5 = db_connect()->table('tastings')->where('id', $this->c->t5)->get()->getRowArray();
        $this->assertNull($t5['group_id']);
        $this->assertGreaterThan(Rows::NOW, $t5['updated_at'], 'my other devices see the change');
        $this->assertSame([$this->c->groupA], array_column($this->expect($this->api('GET', 'groups', [], $this->token('bob')), 200)['items'], 'id'));
    }

    public function testLeaveDeletingTastings(): void
    {
        $this->api('POST', "groups/{$this->c->groupB}/leave", ['keepAsPrivate' => false], $this->token('bob'))->assertStatus(204);

        $db = db_connect();
        $this->assertSame(0, $db->table('tastings')->where('id', $this->c->t5)->countAllResults());
        $this->assertSame(1, $db->table('sync_tombstones')->where('id', $this->c->t5)->where('type', 'tasting')->countAllResults());
        $this->assertSame(1, $db->table('tastings')->where('id', $this->c->t2)->countAllResults(), 'his tasting in A stays');
    }

    public function testLeaveNeedsTheChoice(): void
    {
        $this->expect($this->api('POST', "groups/{$this->c->groupB}/leave", [], $this->token('bob')), 422);
        $this->expect($this->api('POST', "groups/{$this->c->groupB}/leave", ['keepAsPrivate' => 'yes'], $this->token('bob')), 422);
    }

    /** A-GRP-6: the last admin leaves → who joined first becomes admin; the last member leaves → the group goes. */
    public function testLastAdminAndLastMember(): void
    {
        Rows::member($this->c->groupB, $this->c->dave, 'member', '2026-11-29 12:00:00.000000');
        Rows::invite($this->c->groupB, 'K7MQ2X', $this->c->carol);

        $this->api('POST', "groups/{$this->c->groupB}/leave", ['keepAsPrivate' => false], $this->token('carol'))->assertStatus(204);
        $this->assertSame('admin', $this->role($this->c->groupB, $this->c->bob), 'bob joined before dave');
        $this->assertSame('member', $this->role($this->c->groupB, $this->c->dave));

        $this->api('POST', "groups/{$this->c->groupB}/leave", ['keepAsPrivate' => true], $this->token('bob'))->assertStatus(204);
        $this->assertSame('admin', $this->role($this->c->groupB, $this->c->dave));

        $this->api('POST', "groups/{$this->c->groupB}/leave", ['keepAsPrivate' => true], $this->token('dave'))->assertStatus(204);
        $db = db_connect();
        $this->assertSame(0, $db->table('groups')->where('id', $this->c->groupB)->countAllResults());
        $this->assertSame(0, $db->table('group_invites')->where('group_id', $this->c->groupB)->countAllResults());
    }

    // ------------------------------------------------------------------ the tasting evening (A-EVE-1, A-EVE-2)

    public function testTastingEvening(): void
    {
        $bob = $this->token('bob');

        $group = $this->expect($this->api('POST', "groups/{$this->c->groupA}/evening/start", [], $bob), 200)['group'];
        $this->assertNotNull($group['tastingStartedAt']);
        $this->assertNull($group['tastingEndedAt']);

        $group = $this->expect($this->api('POST', "groups/{$this->c->groupA}/evening/stop", [], $bob), 200)['group'];
        $this->assertNotNull($group['tastingEndedAt']);
    }

    public function testStoppingWithoutAStartChangesNothing(): void
    {
        $group = $this->expect($this->api('POST', "groups/{$this->c->groupA}/evening/stop", [], $this->token('alice')), 200)['group'];

        $this->assertNull($group['tastingEndedAt']);
    }

    // ------------------------------------------------------------------ account deletion (A-ACC-1)

    /** The membership eraser ends every membership with A-GRP-6, as when alice deleted her account in pgTAP. */
    public function testDeletedAccountLeavesItsGroups(): void
    {
        $eraser = new MembershipEraser();
        while ($eraser->eraseBatch($this->c->alice, 'unused', 1000) > 0) {
        }

        $this->assertSame('admin', $this->role($this->c->groupA, $this->c->bob), 'bob became admin of A');
        $this->assertSame(0, db_connect()->table('group_members')->where('user_id', $this->c->alice)->countAllResults());
        $this->assertNull(db_connect()->table('tastings')->where('id', $this->c->t1)->get()->getRowArray()['group_id'], 'G-7: her tastings left the group');
    }

    public function testMembershipEraserIsListed(): void
    {
        $this->assertContains(MembershipEraser::class, config('WebweaverCore')->accountDataErasers);
    }

    // ------------------------------------------------------------------ helpers

    private function token(string $name): string
    {
        return $this->tokenFor($this->c->users()[$name]);
    }

    private function role(string $group, int $user): ?string
    {
        return db_connect()->table('group_members')->select('role')->where('group_id', $group)->where('user_id', $user)
            ->get()->getRowArray()['role'] ?? null;
    }
}
