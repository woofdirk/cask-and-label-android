<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Tests\Support\Rows;

/**
 * The hard rule over HTTP (docs/spec/01-rights.md §1): nothing of group B reaches someone who is only in group A, and
 * a row you may not read answers exactly like a missing one (principle 4). Every app route is listed in [ROUTES]
 * with the test that covers it; RouteGuardTest fails for a route that isn't (principle 7).
 */
final class IsolationTest extends ApiTestCase
{
    /** Route ("METHOD path", `*` for an id) => the test here that proves its isolation. */
    public const ROUTES = [
        'GET me'                          => 'testMeShowsOnlyMine',
        'PUT me/profile'                  => 'testProfileChangesOnlyMine',
        'PUT me/free-group'               => 'testFreeGroupOfAnotherGroup',
        'GET groups'                      => 'testGroupListShowsOnlyMine',
        'POST groups'                     => 'testNewGroupShowsNothingOfOthers',
        'GET groups/*/invites'            => 'testGroupRoutesOfAnotherGroupAnswerLikeMissing',
        'POST groups/*/invites'           => 'testGroupRoutesOfAnotherGroupAnswerLikeMissing',
        'DELETE groups/*/invites/*'       => 'testGroupRoutesOfAnotherGroupAnswerLikeMissing',
        'POST groups/*/leave'             => 'testGroupRoutesOfAnotherGroupAnswerLikeMissing',
        'POST groups/*/evening/start'     => 'testGroupRoutesOfAnotherGroupAnswerLikeMissing',
        'POST groups/*/evening/stop'      => 'testGroupRoutesOfAnotherGroupAnswerLikeMissing',
        'POST invites/accept'             => 'testCodesAnswerTheSameWhateverTheGroup',
    ];

    private Cast $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = Cast::make();
    }

    /** R-GRP-1, R-MEM-1, R-INV-1, A-INV-1/2, A-GRP-5, A-EVE-1/2: alice, only in A, gets nothing of B, and changes nothing. */
    public function testGroupRoutesOfAnotherGroupAnswerLikeMissing(): void
    {
        $invite  = Rows::invite($this->c->groupB, 'K7MQ2X', $this->c->carol);
        $alice   = $this->tokenFor($this->c->alice);
        $missing = '00000000-0000-4000-8000-000000000000';
        $routes  = [
            ['GET', 'groups/%s/invites', []],
            ['POST', 'groups/%s/invites', []],
            ['DELETE', 'groups/%s/invites/' . $invite, []],
            ['POST', 'groups/%s/leave', ['keepAsPrivate' => true]],
            ['POST', 'groups/%s/evening/start', []],
            ['POST', 'groups/%s/evening/stop', []],
        ];
        foreach ($routes as [$method, $path, $body]) {
            $ofB      = $this->api($method, sprintf($path, $this->c->groupB), $body, $alice);
            $ofNobody = $this->api($method, sprintf($path, $missing), $body, $alice);
            $label    = $method . ' ' . $path;

            $ofB->assertStatus(404);
            $this->assertSame((string) $ofNobody->getJSON(), (string) $ofB->getJSON(), $label . ': like a missing group');
            $this->assertStringNotContainsString('Groep B', (string) $ofB->getJSON(), $label);
        }

        $db = db_connect();
        $this->assertSame(1, $db->table('group_invites')->where('group_id', $this->c->groupB)->countAllResults(), 'no invite made in B');
        $this->assertNull($db->table('group_invites')->where('id', $invite)->get()->getRowArray()['revoked_at'], 'B\'s code not revoked');
        $this->assertNull($db->table('groups')->where('id', $this->c->groupB)->get()->getRowArray()['tasting_started_at'], 'no evening in B');
        $this->assertSame(2, $db->table('group_members')->where('group_id', $this->c->groupB)->countAllResults());

        // Not a UUID at all: the same answer too.
        $this->assertSame('not_found', $this->expect($this->api('POST', 'groups/x/evening/start', [], $alice), 404)['error']);
    }

    /** R-INV-1: an invite of group B, revoked through group A where alice is admin, is still not found. */
    public function testInviteOfAnotherGroupThroughMyOwnGroup(): void
    {
        $invite = Rows::invite($this->c->groupB, 'K7MQ2X', $this->c->carol);

        $this->expect($this->api('DELETE', "groups/{$this->c->groupA}/invites/{$invite}", [], $this->tokenFor($this->c->alice)), 404);
        $this->assertNull(db_connect()->table('group_invites')->where('id', $invite)->get()->getRowArray()['revoked_at']);
    }

    /** R-GRP-1, R-MEM-1: alice's list has A only, and no name of B's people. */
    public function testGroupListShowsOnlyMine(): void
    {
        $json = (string) $this->api('GET', 'groups', [], $this->tokenFor($this->c->alice))->getJSON();

        $this->assertStringContainsString($this->c->groupA, $json);
        $this->assertStringNotContainsString($this->c->groupB, $json);
        $this->assertStringNotContainsString('Carol', $json);
    }

    /** A new group has only me in it. */
    public function testNewGroupShowsNothingOfOthers(): void
    {
        $group = $this->expect($this->api('POST', 'groups', ['name' => 'Nieuw'], $this->tokenFor($this->c->dave)), 201)['group'];

        $this->assertSame(['Dave'], array_column($group['members'], 'displayName'));
        $this->assertSame([$group['id']], array_column($this->expect($this->api('GET', 'groups', [], $this->tokenFor($this->c->dave)), 200)['items'], 'id'));
    }

    /** A-INV-3: a code is the only way in, and a wrong one says nothing about which groups exist. */
    public function testCodesAnswerTheSameWhateverTheGroup(): void
    {
        $revoked = Rows::invite($this->c->groupB, 'RRRRRR', $this->c->carol);
        db_connect()->table('group_invites')->where('id', $revoked)->update(['revoked_at' => Rows::NOW]);
        $alice = $this->tokenFor($this->c->alice);

        $unknown = (string) $this->api('POST', 'invites/accept', ['code' => 'ZZZZZZ'], $alice)->getJSON();
        $this->assertSame($unknown, (string) $this->api('POST', 'invites/accept', ['code' => 'RRRRRR'], $alice)->getJSON());
        $this->assertFalse((new \App\Libraries\Visibility($this->c->alice))->isMember($this->c->groupB));
    }

    /** R-PRO-1: /me is about me only. */
    public function testMeShowsOnlyMine(): void
    {
        $json = (string) $this->api('GET', 'me', [], $this->tokenFor($this->c->alice))->getJSON();

        $this->assertStringContainsString('Alice', $json);
        $this->assertStringNotContainsString('Bob', $json);
    }

    /** R-PRO-3: only my own profile changes. */
    public function testProfileChangesOnlyMine(): void
    {
        $this->expect($this->api('PUT', 'me/profile', ['displayName' => 'Alicia', 'userId' => $this->c->bob], $this->tokenFor($this->c->alice)), 200);

        $names = array_column(db_connect()->table('profiles')->select('display_name')->orderBy('user_id')->get()->getResultArray(), 'display_name');
        $this->assertSame(['Alicia', 'Bob', 'Carol', 'Dave'], $names);
    }

    /** P-3: someone else's group can't be my free group, and answers like a missing one. */
    public function testFreeGroupOfAnotherGroup(): void
    {
        $this->giveTrial($this->c->carol, 60);
        Rows::member(Rows::group('C', $this->c->carol), $this->c->carol, 'admin');
        $carol = $this->tokenFor($this->c->carol);

        $ofA     = $this->api('PUT', 'me/free-group', ['groupId' => $this->c->groupA], $carol);
        $missing = $this->api('PUT', 'me/free-group', ['groupId' => '00000000-0000-4000-8000-000000000000'], $carol);
        $ofA->assertStatus(403);
        $this->assertSame((string) $missing->getJSON(), (string) $ofA->getJSON());
    }
}
