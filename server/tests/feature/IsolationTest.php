<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Tests\Support\Rows;
use Tests\Support\TestJpeg;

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
        'GET bottles'                     => 'testSearchFindsOnlyReadableBottles',
        'GET bottles/*'                   => 'testUnreadableBottleAnswersLikeMissing',
        'PUT bottles/*'                   => 'testSomeoneElsesBottleCannotBeWritten',
        'DELETE bottles/*'                => 'testUnreadableBottleAnswersLikeMissing',
        'PUT bottles/*/holders/me'        => 'testUnreadableBottleAnswersLikeMissing',
        'DELETE bottles/*/holders/me'     => 'testHolderRemovalOnlyMine',
        'PUT bottles/*/label/file'        => 'testFilesOnlyByTheCreator',
        'PUT bottles/*/photos/*/file'     => 'testFilesOnlyByTheCreator',
        'GET groups/*/snapshot'           => 'testSnapshotOfAnotherGroupAnswersLikeMissing',
        'GET me/data'                     => 'testMyDataHasOnlyMineAndMyList',
        'GET me/changes'                  => 'testMyChangesHaveOnlyMine',
        'POST scan'                       => 'testScanIsOnlyAboutMe',
        'GET account/export'              => 'testExportHasOnlyMine',
        'GET releases/*'                  => 'testReleasesTellNothingAboutAnyone',
        'PUT tastings/*'                  => 'testTastingsOnlyMineAndOnlyMyGroups',
        'DELETE tastings/*'               => 'testTastingsOnlyMineAndOnlyMyGroups',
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

    // ------------------------------------------------------------------ bottles

    /** R-BOT-1, R-HOL-2, principle 4: alice and f2 (carol's, tasted only in B) answer like a missing bottle. */
    public function testUnreadableBottleAnswersLikeMissing(): void
    {
        $alice   = $this->tokenFor($this->c->alice);
        $missing = '00000000-0000-4000-8000-000000000000';

        foreach ([['GET', 'bottles/%s'], ['PUT', 'bottles/%s/holders/me']] as [$method, $path]) {
            $ofF2      = $this->api($method, sprintf($path, $this->c->f2), [], $alice);
            $ofNothing = $this->api($method, sprintf($path, $missing), [], $alice);
            $ofF2->assertStatus(404);
            $this->assertSame((string) $ofNothing->getJSON(), (string) $ofF2->getJSON(), "$method $path");
            $this->assertStringNotContainsString('Islay', (string) $ofF2->getJSON());
        }
        $this->api('DELETE', "bottles/{$this->c->f2}", [], $alice)->assertStatus(204);
        $this->api('DELETE', "bottles/{$missing}", [], $alice)->assertStatus(204);

        $db = db_connect();
        $this->assertSame(1, $db->table('bottles')->where('id', $this->c->f2)->countAllResults(), 'f2 still there');
        $this->assertSame(0, $db->table('bottle_holders')->where('bottle_id', $this->c->f2)->where('user_id', $this->c->alice)->countAllResults());
        $this->assertSame(2, $db->table('tastings')->where('bottle_id', $this->c->f2)->countAllResults());
    }

    /** R-BOT-1 (d): bob reads f2 through B, with its photo and only the holders he may see. */
    public function testReadableBottleShowsOnlyWhatIMaySee(): void
    {
        Rows::holder($this->c->f2, $this->c->dave, $this->c->dave);
        $bottle = $this->expect($this->api('GET', "bottles/{$this->c->f2}", [], $this->tokenFor($this->c->bob)), 200)['bottle'];

        $this->assertSame('Pending Islay Cask', $bottle['name']);
        $this->assertSame(['Bob'], array_column($bottle['holders'], 'displayName'), 'not dave: no shared group with bob');
        $this->assertCount(1, $bottle['photos']);
    }

    /** R-BOT-3: a bottle of someone else, readable or not, can't be written; it answers id_taken and stays as it was. */
    public function testSomeoneElsesBottleCannotBeWritten(): void
    {
        foreach (['alice' => $this->c->alice, 'bob' => $this->c->bob] as $name => $user) {
            $body = $this->expect($this->api('PUT', "bottles/{$this->c->f2}", ['name' => 'Overgenomen', 'editedAt' => '2027-01-01T00:00:00.000Z'], $this->tokenFor($user)), 409);
            $this->assertSame('id_taken', $body['error'], $name);
        }
        $this->assertSame('Pending Islay Cask', db_connect()->table('bottles')->where('id', $this->c->f2)->get()->getRowArray()['name']);
    }

    /** R-BOT-1 in the search: only bottles I may read, never another group's. */
    public function testSearchFindsOnlyReadableBottles(): void
    {
        $json = (string) $this->api('GET', 'bottles', ['q' => 'Cask'], $this->tokenFor($this->c->alice))->getJSON();
        $this->assertStringNotContainsString('Islay', $json);

        $json = (string) $this->api('GET', 'bottles', ['q' => 'Bottle'], $this->tokenFor($this->c->dave))->getJSON();
        $this->assertStringNotContainsString('Shelf', $json);
        $this->assertStringNotContainsString('Private', $json);
    }

    /** R-HOL-3: "off my list" only ever removes me. */
    public function testHolderRemovalOnlyMine(): void
    {
        $this->api('DELETE', "bottles/{$this->c->f2}/holders/me", [], $this->tokenFor($this->c->carol))->assertStatus(204);

        $this->assertSame(1, db_connect()->table('bottle_holders')->where('bottle_id', $this->c->f2)->where('user_id', $this->c->bob)->countAllResults());
    }

    /** R-FIL-2, gap G-4: files only for the creator's own pending bottle; unreadable answers like missing. */
    public function testFilesOnlyByTheCreator(): void
    {
        db_connect()->table('bottles')->where('id', $this->c->f2)->update(['label_photo_sha256' => hash('sha256', TestJpeg::bytes())]);
        $missing = '00000000-0000-4000-8000-000000000000';
        $photo   = $this->c->f2Photo;

        foreach (["bottles/%s/label/file", "bottles/%s/photos/{$photo}/file"] as $path) {
            $ofF2      = $this->upload(sprintf($path, $this->c->f2), TestJpeg::bytes(), $this->tokenFor($this->c->alice));
            $ofNothing = $this->upload(sprintf($path, $missing), TestJpeg::bytes(), $this->tokenFor($this->c->alice));
            $ofF2->assertStatus(404);
            $this->assertSame((string) $ofNothing->response()->getBody(), (string) $ofF2->response()->getBody(), $path);

            $this->assertSame('not_allowed', $this->expect($this->upload(sprintf($path, $this->c->f2), TestJpeg::bytes(), $this->tokenFor($this->c->bob)), 403)['error'], 'bob reads f2 but it isn\'t his');
        }
        $this->assertSame(0, db_connect()->table('files')->countAllResults());
    }

    // ------------------------------------------------------------------ tastings

    /** R-TAS-2, R-TAS-3, R-TAS-4: only my own, only in my groups, only for bottles I may read. */
    public function testTastingsOnlyMineAndOnlyMyGroups(): void
    {
        $alice  = $this->tokenFor($this->c->alice);
        $mine   = ['bottleId' => $this->c->f1, 'groupId' => null, 'scoreHalfSteps' => 2, 'tastedAt' => '2026-11-30T20:00:00Z', 'editedAt' => '2027-01-01T00:00:00.000Z'];

        $this->assertSame('id_taken', $this->expect($this->api('PUT', "tastings/{$this->c->t2}", $mine, $alice), 409)['error'], 'bob\'s tasting');
        $this->assertSame('id_taken', $this->expect($this->api('PUT', "tastings/{$this->c->t3}", $mine, $alice), 409)['error'], 'carol\'s, in B');
        $this->assertSame('not_a_member', $this->expect($this->api('PUT', 'tastings/' . \Webweaver\Core\Libraries\Uuid::v4(), ['groupId' => $this->c->groupB] + $mine, $alice), 403)['error']);
        $this->assertSame('bottle_unknown', $this->expect($this->api('PUT', 'tastings/' . \Webweaver\Core\Libraries\Uuid::v4(), ['bottleId' => $this->c->f2] + $mine, $alice), 422)['error'], 'G-3');

        $this->api('DELETE', "tastings/{$this->c->t2}", [], $alice)->assertStatus(204);
        $this->api('DELETE', "tastings/{$this->c->t3}", [], $alice)->assertStatus(204);

        $db = db_connect();
        $this->assertSame(14, (int) $db->table('tastings')->where('id', $this->c->t2)->get()->getRowArray()['score_half_steps']);
        $this->assertSame(1, $db->table('tastings')->where('id', $this->c->t3)->countAllResults());
        $this->assertSame(0, $db->table('sync_tombstones')->countAllResults(), 'no markers for rows that aren\'t mine');
    }

    // ------------------------------------------------------------------ data down

    /** 03-sync.md §5: a snapshot of a group I'm not in answers like a missing group, also with its ETag. */
    public function testSnapshotOfAnotherGroupAnswersLikeMissing(): void
    {
        $alice   = $this->tokenFor($this->c->alice);
        $ofB     = $this->api('GET', "groups/{$this->c->groupB}/snapshot", [], $alice);
        $missing = $this->api('GET', 'groups/00000000-0000-4000-8000-000000000000/snapshot', [], $alice);

        $ofB->assertStatus(404);
        $this->assertSame((string) $missing->getJSON(), (string) $ofB->getJSON());
        $this->assertSame('', $ofB->response()->getHeaderLine('ETag'));

        // bob's snapshot of A shows nothing of B.
        $json = (string) $this->api('GET', "groups/{$this->c->groupA}/snapshot", [], $this->tokenFor($this->c->bob))->getJSON();
        foreach ([$this->c->t3, $this->c->t5, $this->c->f2, $this->c->f3, $this->c->f6, 'Carol'] as $notInA) {
            $this->assertStringNotContainsString($notInA, $json);
        }
    }

    /** 03-sync.md §6: the restore has my rows and the readable bottles on my list, nothing else. */
    public function testMyDataHasOnlyMineAndMyList(): void
    {
        // alice has f2 (now unreadable for her) on her list from before: it isn't handed out.
        Rows::holder($this->c->f2, $this->c->alice, $this->c->alice);
        $items = $this->expect($this->api('GET', 'me/data', [], $this->tokenFor($this->c->alice)), 200)['items'];

        $ids = array_column($items, 'id');
        sort($ids);
        $expected = [$this->c->f4, $this->c->f5, $this->c->t1];
        sort($expected);
        $this->assertSame($expected, $ids);
    }

    /** 03-sync.md §6: the changes feed has only my own rows and my own delete markers. */
    public function testMyChangesHaveOnlyMine(): void
    {
        config('WebweaverCore')->settleSeconds = 0;
        try {
            $this->api('DELETE', "tastings/{$this->c->t2}", [], $this->tokenFor($this->c->bob))->assertStatus(204);
            $items = $this->expect($this->api('GET', 'me/changes', [], $this->tokenFor($this->c->alice)), 200)['items'];
        } finally {
            config('WebweaverCore')->settleSeconds = 2;
        }

        $ids = array_column($items, 'id');
        sort($ids);
        $expected = [$this->c->f4, $this->c->f5, $this->c->t1];
        sort($expected);
        $this->assertSame($expected, $ids, 'not bob\'s delete marker of t2');
    }

    // ------------------------------------------------------------------ scan, export, releases

    /** P-4: a scan uses only my own Premium and my own daily count; it stores nothing. */
    public function testScanIsOnlyAboutMe(): void
    {
        $this->giveTrial($this->c->bob);
        \Config\Services::injectMock('labelReader', new \Tests\Support\FakeLabelReader(['name' => ['value' => 'X', 'confidence' => 1]]));
        try {
            $this->assertSame('premium_required', $this->expect($this->upload('scan', TestJpeg::bytes(), $this->tokenFor($this->c->alice), null, 'POST'), 403)['error'], 'bob\'s trial isn\'t alice\'s');
            $this->expect($this->upload('scan', TestJpeg::bytes(), $this->tokenFor($this->c->bob), null, 'POST'), 200);
        } finally {
            \Config\Services::resetSingle('labelReader');
        }

        $db = db_connect();
        $this->assertSame(1, (int) $db->table('usage_counters')->where('user_id', $this->c->bob)->get()->getRowArray()['used']);
        $this->assertSame(0, $db->table('usage_counters')->where('user_id', $this->c->alice)->countAllResults());
        $this->assertSame(0, $db->table('files')->countAllResults(), 'the photo isn\'t kept');
    }

    /** The export has my data only: nothing of group B for alice, no other member's tastings of my groups. */
    public function testExportHasOnlyMine(): void
    {
        $json = (string) $this->api('GET', 'account/export', [], $this->tokenFor($this->c->alice))->response()->getBody();

        foreach ([$this->c->t2, $this->c->t3, $this->c->t5, $this->c->f2, $this->c->groupB, 'Carol', 'Groep B'] as $notMine) {
            $this->assertStringNotContainsString($notMine, $json);
        }
        $this->assertStringContainsString($this->c->t1, $json);
    }

    /** R-REL-1: public, and only about app versions. */
    public function testReleasesTellNothingAboutAnyone(): void
    {
        db_connect()->table('app_releases')->insert([
            'platform' => 'android', 'latest_build' => 2, 'latest_version' => '0.2', 'minimum_build' => 1, 'updated_at' => '2026-11-30 12:00:00',
        ]);
        $body = $this->expect($this->api('GET', 'releases/android'), 200);

        $this->assertSame(['latestBuild', 'latestVersion', 'minimumBuild', 'message', 'updateUrl', 'updatedAt'], array_keys($body));
    }
}
