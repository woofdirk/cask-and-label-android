<?php

namespace Tests\Feature;

use App\Libraries\Erasers\BottleEraser;
use App\Libraries\Erasers\MembershipEraser;
use App\Libraries\Erasers\TastingEraser;
use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Webweaver\Core\Libraries\Uuid;

/** Tastings over HTTP (02-api.md §6; 03-sync.md §3–4; R-TAS) and account deletion of the app's data (A-ACC-1). */
final class TastingsTest extends ApiTestCase
{
    private Cast $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = Cast::make();
    }

    public function testCreatePrivateAndInAGroup(): void
    {
        $private = $this->expect($this->putTasting('alice', Uuid::v4(), $this->tasting()), 201)['tasting'];
        $this->assertNull($private['groupId']);
        $this->assertSame(15, $private['scoreHalfSteps']);
        $this->assertSame(['vanille'], $private['flavorWords']);
        $this->assertSame(54.95, $private['pricePaidEur']);
        $this->assertSame('2026-11-29T20:00:00.000Z', $private['tastedAt']);

        $shared = $this->expect($this->putTasting('alice', Uuid::v4(), $this->tasting(['groupId' => $this->c->groupA])), 201)['tasting'];
        $this->assertSame($this->c->groupA, $shared['groupId']);
    }

    /** R-TAS-2: the owner is the caller, whatever the body says. */
    public function testOwnerFromTheToken(): void
    {
        $id = Uuid::v4();
        $this->putTasting('alice', $id, $this->tasting(['userId' => $this->c->bob]));

        $this->assertSame($this->c->alice, (int) db_connect()->table('tastings')->where('id', $id)->get()->getRowArray()['user_id']);
    }

    /** 03-sync.md §4. */
    public function testResendStaleAndGone(): void
    {
        $id = Uuid::v4();
        $this->expect($this->putTasting('alice', $id, $this->tasting(['scoreHalfSteps' => 10, 'editedAt' => '2026-11-30T10:00:00.000Z'])), 201);
        $this->expect($this->putTasting('alice', $id, $this->tasting(['scoreHalfSteps' => 10, 'editedAt' => '2026-11-30T10:00:00.000Z'])), 200);
        $this->expect($this->putTasting('alice', $id, $this->tasting(['scoreHalfSteps' => 18, 'editedAt' => '2026-11-30T12:00:00.000Z'])), 200);

        $stale = $this->expect($this->putTasting('alice', $id, $this->tasting(['scoreHalfSteps' => 4, 'editedAt' => '2026-11-30T11:00:00.000Z'])), 200);
        $this->assertTrue($stale['stale']);
        $this->assertSame(18, $stale['tasting']['scoreHalfSteps']);

        $this->api('DELETE', "tastings/{$id}", [], $this->token('alice'))->assertStatus(204);
        $this->api('DELETE', "tastings/{$id}", [], $this->token('alice'))->assertStatus(204);
        $this->assertSame('gone', $this->expect($this->putTasting('alice', $id, $this->tasting()), 410)['error']);
    }

    /** R-TAS-3: moving a tasting to a group I'm not in, or private again. */
    public function testMovingBetweenGroups(): void
    {
        // bob is in A and B: he moves his t2 from A to B.
        $moved = $this->expect($this->putTasting('bob', $this->c->t2, $this->tasting(['groupId' => $this->c->groupB, 'editedAt' => '2026-12-01T00:00:00.000Z'])), 200)['tasting'];
        $this->assertSame($this->c->groupB, $moved['groupId']);

        // alice isn't in B.
        $this->assertSame('not_a_member',$this->expect($this->putTasting('alice', $this->c->t1, $this->tasting(['groupId' => $this->c->groupB])), 403)['error']);

        $private = $this->expect($this->putTasting('alice', $this->c->t1, $this->tasting(['groupId' => null, 'editedAt' => '2026-12-01T00:00:00.000Z'])), 200)['tasting'];
        $this->assertNull($private['groupId']);
    }

    /** G-3: only for a bottle I may read; unknown and unreadable answer the same. */
    public function testBottleMustBeReadable(): void
    {
        $unreadable = $this->expect($this->putTasting('alice', Uuid::v4(), $this->tasting(['bottleId' => $this->c->f2])), 422);
        $missing    = $this->expect($this->putTasting('alice', Uuid::v4(), $this->tasting(['bottleId' => Uuid::v4()])), 422);

        $this->assertSame('bottle_unknown', $unreadable['error']);
        $this->assertSame($missing, $unreadable);
    }

    public function testInvalidTastings(): void
    {
        $fields = $this->expect($this->putTasting('alice', Uuid::v4(), $this->tasting([
            'scoreHalfSteps' => 21, 'nose' => str_repeat('x', 4001), 'pricePaidEur' => -1, 'tastedAt' => 'gisteren', 'bottleId' => 'f1',
        ])), 422)['fields'];
        $this->assertEqualsCanonicalizing(['scoreHalfSteps', 'nose', 'pricePaidEur', 'tastedAt', 'bottleId'], array_keys($fields));

        $body = $this->tasting();
        unset($body['groupId']);
        $this->assertArrayHasKey('groupId', $this->expect($this->putTasting('alice', Uuid::v4(), $body), 422)['fields'], 'groupId is always sent');
    }

    // ------------------------------------------------------------------ account deletion (A-ACC-1)

    /**
     * The erasers in their order, then the account row (as the core does): carol's tastings go, her untasted pending
     * bottles go, f2 (bob tasted it) stays without creator, her group B gets an admin.
     */
    public function testAccountDeletionOfTheAppsData(): void
    {
        $this->assertSame([TastingEraser::class, BottleEraser::class, MembershipEraser::class], config('WebweaverCore')->accountDataErasers);
        foreach (config('WebweaverCore')->accountDataErasers as $class) {
            $eraser = new $class();
            while ($eraser->eraseBatch($this->c->carol, 'unused', 2) > 0) {
            }
        }
        $db = db_connect();
        $db->table('users')->where('id', $this->c->carol)->delete();

        $this->assertSame(0, $db->table('tastings')->whereIn('id', [$this->c->t3, $this->c->t4])->countAllResults());
        $this->assertSame(0, $db->table('bottles')->whereIn('id', [$this->c->f3, $this->c->f6])->countAllResults());
        $f2 = $db->table('bottles')->where('id', $this->c->f2)->get()->getRowArray();
        $this->assertNotNull($f2, 'bob tasted f2');
        $this->assertNull($f2['created_by']);
        $this->assertSame(1, $db->table('bottle_holders')->where('bottle_id', $this->c->f2)->where('user_id', $this->c->bob)->countAllResults(), 'bob still holds it');
        $this->assertSame('admin', $db->table('group_members')->where('group_id', $this->c->groupB)->where('user_id', $this->c->bob)->get()->getRowArray()['role']);
    }

    // ------------------------------------------------------------------ helpers

    private function putTasting(string $who, string $id, array $body): \CodeIgniter\Test\TestResponse
    {
        return $this->api('PUT', "tastings/{$id}", $body, $this->tokenFor($this->c->users()[$who]));
    }

    private function tasting(array $over = []): array
    {
        return $over + [
            'bottleId' => $this->c->f1, 'groupId' => null, 'scoreHalfSteps' => 15, 'nose' => 'Rozijn', 'palate' => null,
            'finish' => '', 'flavorWords' => ['vanille'], 'pricePaidEur' => 54.95, 'tastedAt' => '2026-11-29T20:00:00Z',
            'editedAt' => '2026-11-30T10:00:00.000Z',
        ];
    }

    private function token(string $name): string
    {
        return $this->tokenFor($this->c->users()[$name]);
    }
}
