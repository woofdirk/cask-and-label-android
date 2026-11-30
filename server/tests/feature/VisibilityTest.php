<?php

namespace Tests\Feature;

use App\Libraries\Visibility;
use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Tests\Support\Rows;

/**
 * The visibility layer against the isolation cast (docs/spec/01-rights.md §3–4, §9). Each test names the rules it
 * proves. The same rules get tests over HTTP as the endpoints are built.
 */
final class VisibilityTest extends ApiTestCase
{
    private Cast $cast;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cast = Cast::make();
    }

    // ------------------------------------------------------------------ helpers (§3)

    public function testMembershipHelpers(): void
    {
        $c = $this->cast;

        $this->assertTrue($this->as($c->alice)->isAdmin($c->groupA));
        $this->assertTrue($this->as($c->bob)->isMember($c->groupB));
        $this->assertFalse($this->as($c->bob)->isAdmin($c->groupB));
        $this->assertFalse($this->as($c->alice)->isMember($c->groupB));
        $this->assertFalse($this->as($c->dave)->isMember($c->groupA));
        $this->assertNull($this->as($c->dave)->role($c->groupB));
    }

    public function testSharesGroupWith(): void
    {
        $c = $this->cast;

        $this->assertTrue($this->as($c->alice)->sharesGroupWith($c->bob));
        $this->assertTrue($this->as($c->bob)->sharesGroupWith($c->carol));
        $this->assertFalse($this->as($c->alice)->sharesGroupWith($c->carol));
        $this->assertFalse($this->as($c->dave)->sharesGroupWith($c->dave), 'nobody is their own co-member without a group');
    }

    // ------------------------------------------------------------------ reads (§4)

    /** R-TAS-1: alice sees only hers and A's; bob A and B; carol hers and B's (also her private one); dave nothing. */
    public function testTastingsPerPerson(): void
    {
        $c = $this->cast;

        $this->assertSameIds([$c->t1, $c->t2], $this->tastingIds($c->alice));
        $this->assertSameIds([$c->t1, $c->t2, $c->t3, $c->t5], $this->tastingIds($c->bob));
        $this->assertSameIds([$c->t3, $c->t4, $c->t5], $this->tastingIds($c->carol));
        $this->assertSameIds([], $this->tastingIds($c->dave));
    }

    /** R-BOT-1 (a)–(e) per person. */
    public function testBottlesPerPerson(): void
    {
        $c = $this->cast;

        // alice: approved f1, her own f4 and f5. Not f2 (tasted only in B), not carol's shelf (no shared group).
        $this->assertSame(['f1', 'f4', 'f5'], $this->bottleNames($c->alice));
        // bob: f1; f2 through B's tastings; carol's f3 and f6 and alice's f4 shared with their groups; not alice's private f5.
        $this->assertSame(['f1', 'f2', 'f3', 'f4', 'f6'], $this->bottleNames($c->bob));
        // carol: f1 and her own; not alice's shelf bottle (no shared group).
        $this->assertSame(['f1', 'f2', 'f3', 'f6'], $this->bottleNames($c->carol));
        // dave: only the approved one.
        $this->assertSame(['f1'], $this->bottleNames($c->dave));
    }

    /** R-BOT-1 (c): a catalog admin reads every bottle. */
    public function testCatalogAdminReadsAllBottles(): void
    {
        db_connect()->table('catalog_admins')->insert(['user_id' => $this->cast->dave]);

        $this->assertSame(['f1', 'f2', 'f3', 'f4', 'f5', 'f6'], $this->bottleNames($this->cast->dave));
    }

    /** R-BOT-1 (e): a private bottle stays with its creator, also for co-members. */
    public function testPrivateBottleOnlyForItsCreator(): void
    {
        $c = $this->cast;

        $this->assertTrue($this->as($c->alice)->canReadBottle($c->f5));
        $this->assertFalse($this->as($c->bob)->canReadBottle($c->f5));
    }

    /** R-BOT-1 (d): a tasting shared with a group makes even a private bottle readable for that group. */
    public function testTastingInAGroupSharesThePrivateBottle(): void
    {
        $c = $this->cast;
        Rows::tasting($c->alice, $c->f5, $c->groupA);

        $this->assertTrue($this->as($c->bob)->canReadBottle($c->f5));
        $this->assertFalse($this->as($c->carol)->canReadBottle($c->f5));
    }

    /** R-PHO-1: photos follow the bottle. */
    public function testPhotosFollowTheBottle(): void
    {
        $c = $this->cast;

        $this->assertSame(0, $this->as($c->alice)->bottlePhotos()->where('ph.bottle_id', $c->f2)->countAllResults());
        $this->assertSame(0, $this->as($c->dave)->bottlePhotos()->countAllResults());
        $this->assertSame(1, $this->as($c->bob)->bottlePhotos()->where('ph.bottle_id', $c->f2)->countAllResults());
        $this->assertSame(1, $this->as($c->carol)->bottlePhotos()->countAllResults());
    }

    /** R-HOL-1: the holder, the adder and the holder's co-members, and only for readable bottles. */
    public function testHolders(): void
    {
        $c = $this->cast;

        $this->assertSame(1, $this->as($c->bob)->holders()->countAllResults(), 'bob sees that he holds f2');
        $this->assertSame(1, $this->as($c->carol)->holders()->countAllResults(), 'carol added it');
        $this->assertSame(0, $this->as($c->alice)->holders()->countAllResults(), 'alice may not read f2, though bob is her co-member');
        $this->assertSame(0, $this->as($c->dave)->holders()->countAllResults(), 'dave shares no group');

        // A holder of a bottle alice may read, but who isn't her co-member: not shown.
        Rows::holder($c->f1, $c->carol, $c->carol);
        $this->assertSame(0, $this->as($c->alice)->holders()->where('h.bottle_id', $c->f1)->countAllResults());
        $this->assertSame(1, $this->as($c->bob)->holders()->where('h.bottle_id', $c->f1)->countAllResults());
    }

    /** R-PRO-1: me and my co-members. */
    public function testProfiles(): void
    {
        $c = $this->cast;

        $this->assertSame(['Alice', 'Bob'], $this->displayNames($c->alice));
        $this->assertSame(['Alice', 'Bob', 'Carol'], $this->displayNames($c->bob));
        $this->assertSame(['Dave'], $this->displayNames($c->dave));
    }

    /** R-GRP-1, R-MEM-1: groups and their members, only for members. */
    public function testGroupsAndMembers(): void
    {
        $c = $this->cast;

        $this->assertSameIds([$c->groupA], $this->column($this->as($c->alice)->groups(), 'g.id'));
        $this->assertSameIds([$c->groupA, $c->groupB], $this->column($this->as($c->bob)->groups(), 'g.id'));
        $this->assertSameIds([$c->groupB], $this->column($this->as($c->carol)->groups(), 'g.id'));
        $this->assertSame(0, $this->as($c->dave)->groups()->countAllResults());

        $this->assertSame(0, $this->as($c->alice)->members()->where('m.group_id', $c->groupB)->countAllResults());
        $this->assertSame(2, $this->as($c->carol)->members()->where('m.group_id', $c->groupB)->countAllResults());
    }

    /** R-INV-1: invites only for the group's admins. */
    public function testInvitesOnlyForAdmins(): void
    {
        $c = $this->cast;
        Rows::invite($c->groupB, 'K7MQ2X', $c->carol);

        $this->assertSame(1, $this->as($c->carol)->invites()->countAllResults());
        $this->assertSame(0, $this->as($c->bob)->invites()->countAllResults(), 'bob is only a member of B');
        $this->assertSame(0, $this->as($c->alice)->invites()->countAllResults());
    }

    /** §3: a single read and the list agree, for every person and every bottle, tasting and photo. */
    public function testListsAndSingleReadsAgree(): void
    {
        db_connect()->table('catalog_admins')->insert(['user_id' => $this->cast->dave]);
        foreach ($this->cast->users() as $name => $user) {
            $v      = $this->as($user);
            $listed = $this->column($v->bottles(), 'b.id');
            foreach ($this->cast->bottles() as $bottleName => $bottle) {
                $this->assertSame(in_array($bottle, $listed, true), $v->canReadBottle($bottle), "$name / $bottleName");
            }
        }
    }

    // ------------------------------------------------------------------ writes (§4)

    /** R-BOT-3, R-PHO-2, R-FIL-2: the creator, while pending. */
    public function testChangingABottle(): void
    {
        $c = $this->cast;

        $this->assertTrue($this->as($c->carol)->canChangeBottle($this->bottle($c->f2)));
        $this->assertFalse($this->as($c->bob)->canChangeBottle($this->bottle($c->f2)), 'bob may read f2, not change it');
        $this->assertFalse($this->as($c->carol)->canChangeBottle($this->bottle($c->f1)), 'approved, nobody\'s');

        db_connect()->table('bottles')->where('id', $c->f2)->update(['status' => 'approved']);
        $this->assertFalse($this->as($c->carol)->canChangeBottle($this->bottle($c->f2)), 'not pending any more');
    }

    /** R-BOT-5: the creator, while pending, and only without tastings of others. */
    public function testDeletingABottle(): void
    {
        $c = $this->cast;

        $this->assertTrue($this->as($c->carol)->canDeleteBottle($this->bottle($c->f3)), 'untasted');
        $this->assertFalse($this->as($c->carol)->canDeleteBottle($this->bottle($c->f2)), 'bob\'s t5 refers to it');
        $this->assertFalse($this->as($c->bob)->canDeleteBottle($this->bottle($c->f2)));
        $this->assertFalse($this->as($c->carol)->canDeleteBottle($this->bottle($c->f1)));

        // Her own tastings don't block it: the server deletes those first.
        Rows::tasting($c->carol, $c->f3);
        $this->assertTrue($this->as($c->carol)->canDeleteBottle($this->bottle($c->f3)));
    }

    /** R-HOL-2: me or a co-member, on a bottle I may read. */
    public function testAddingAHolder(): void
    {
        $c = $this->cast;

        $this->assertTrue($this->as($c->alice)->canAddHolder($c->f1, $c->bob), 'group mate bob');
        $this->assertFalse($this->as($c->alice)->canAddHolder($c->f1, $c->carol), 'no shared group');
        $this->assertFalse($this->as($c->alice)->canAddHolder($c->f2, $c->alice), 'f2 is not readable for alice');
        $this->assertTrue($this->as($c->bob)->canAddHolder($c->f4, $c->bob), 'bob puts alice\'s shared bottle on his list');
        $this->assertTrue($this->as($c->dave)->canAddHolder($c->f1, $c->dave), 'myself, without any group');
    }

    /** R-HOL-3: the adder or the holder. */
    public function testRemovingAHolder(): void
    {
        $c      = $this->cast;
        $holder = ['user_id' => $c->bob, 'added_by' => $c->carol];

        $this->assertTrue($this->as($c->bob)->canRemoveHolder($holder));
        $this->assertTrue($this->as($c->carol)->canRemoveHolder($holder));
        $this->assertFalse($this->as($c->alice)->canRemoveHolder($holder));
        $this->assertFalse($this->as($c->alice)->canRemoveHolder(['user_id' => $c->bob, 'added_by' => null]));
    }

    /** R-TAS-2, R-TAS-3, gap G-3: only into my groups, and only for bottles I may read. */
    public function testPlacingATasting(): void
    {
        $c = $this->cast;

        $this->assertSame('not_a_member', $this->as($c->alice)->tastingPlacementError($c->groupB, $c->f1));
        $this->assertNull($this->as($c->alice)->tastingPlacementError($c->groupA, $c->f1));
        $this->assertNull($this->as($c->alice)->tastingPlacementError(null, $c->f1));
        // G-3: with the id of a bottle she may not read, alice can't share it with group A, nor keep it private.
        $this->assertSame('bottle_unknown', $this->as($c->alice)->tastingPlacementError($c->groupA, $c->f2));
        $this->assertSame('bottle_unknown', $this->as($c->alice)->tastingPlacementError(null, $c->f2));
        $this->assertSame('bottle_unknown', $this->as($c->alice)->tastingPlacementError(null, '00000000-0000-4000-8000-000000000000'));
    }

    /** R-TAS-3, R-TAS-4: only my own. */
    public function testChangingATasting(): void
    {
        $c = $this->cast;

        $this->assertTrue($this->as($c->bob)->canChangeTasting(['user_id' => $c->bob]));
        $this->assertFalse($this->as($c->alice)->canChangeTasting(['user_id' => $c->bob]), 'alice cannot edit bob\'s tasting');
    }

    // ------------------------------------------------------------------ membership changes

    /** After bob leaves B with his tastings made private, carol no longer sees them (pgTAP: "after bob left"). */
    public function testLeavingHidesMyTastingsFromTheGroup(): void
    {
        $c  = $this->cast;
        $db = db_connect();
        $db->table('tastings')->where('group_id', $c->groupB)->where('user_id', $c->bob)->update(['group_id' => null]);
        $db->table('group_members')->where('group_id', $c->groupB)->where('user_id', $c->bob)->delete();

        $this->assertSameIds([$c->t3, $c->t4], $this->tastingIds($c->carol));
        $this->assertFalse($this->as($c->carol)->sharesGroupWith($c->bob));
        $this->assertSame(['Carol'], $this->displayNames($c->carol));
    }

    /** dave joins B: he sees B's tastings and carol's shelf bottle, and still nothing of A. */
    public function testJoiningShowsTheGroupAndNothingElse(): void
    {
        $c = $this->cast;
        Rows::member($c->groupB, $c->dave);

        $this->assertSameIds([$c->t3, $c->t5], $this->tastingIds($c->dave));
        $this->assertSame(['f1', 'f2', 'f3', 'f6'], $this->bottleNames($c->dave));
        $this->assertFalse($this->as($c->dave)->isMember($c->groupA));
    }

    // ------------------------------------------------------------------ ids from requests

    public function testIdsFromRequestsAreBound(): void
    {
        $c = $this->cast;

        $this->assertFalse($this->as($c->dave)->canReadBottle("x' OR '1'='1"));
        $this->assertFalse($this->as($c->dave)->isMember("x' OR '1'='1"));
    }

    // ------------------------------------------------------------------ helpers

    private function as(int $user): Visibility
    {
        return new Visibility($user);
    }

    /** @return list<string> */
    private function tastingIds(int $user): array
    {
        return $this->column($this->as($user)->tastings(), 't.id');
    }

    /** @return list<string> cast names (f1 …) of the bottles [user] may read, sorted */
    private function bottleNames(int $user): array
    {
        $names = array_flip($this->cast->bottles());
        $ids   = $this->column($this->as($user)->bottles(), 'b.id');
        $out   = array_map(static fn (string $id) => $names[$id] ?? $id, $ids);
        sort($out);

        return $out;
    }

    /** @return list<string> */
    private function displayNames(int $user): array
    {
        $out = $this->column($this->as($user)->profiles(), 'p.display_name');
        sort($out);

        return $out;
    }

    private function bottle(string $id): array
    {
        return db_connect()->table('bottles')->where('id', $id)->get()->getRowArray();
    }

    /** @return list<string> */
    private function column(\CodeIgniter\Database\BaseBuilder $query, string $column): array
    {
        return array_map('strval', array_column($query->select($column . ' AS v')->get()->getResultArray(), 'v'));
    }

    /** @param list<string> $expected */
    private function assertSameIds(array $expected, array $actual): void
    {
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);
    }
}
