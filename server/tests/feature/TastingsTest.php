<?php

namespace Tests\Feature;

use App\Libraries\Erasers\BottleEraser;
use App\Libraries\Erasers\HolderEraser;
use App\Libraries\Erasers\MembershipEraser;
use App\Libraries\Erasers\TastingEraser;
use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Tests\Support\TestJpeg;
use Webweaver\Core\Libraries\Files\FileStore;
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
     * The erasers in their order, the core's file step, then the account row (as the core does): carol's tastings go,
     * her bottles nobody else uses go, f2 (bob tasted it and holds it) stays without creator and keeps its photo; her
     * group B gets an admin.
     */
    public function testAccountDeletionOfTheAppsData(): void
    {
        $this->assertSame([TastingEraser::class, BottleEraser::class, HolderEraser::class, MembershipEraser::class], config('WebweaverCore')->accountDataErasers);
        $label = $this->giveLabel($this->c->f2, $this->c->carol);
        $this->deleteAccount($this->c->carol);

        $db = db_connect();
        $this->assertSame(0, $db->table('tastings')->whereIn('id', [$this->c->t3, $this->c->t4])->countAllResults());
        $this->assertSame(0, $db->table('bottles')->whereIn('id', [$this->c->f3, $this->c->f6])->countAllResults());
        $f2 = $db->table('bottles')->where('id', $this->c->f2)->get()->getRowArray();
        $this->assertNotNull($f2, 'bob tasted f2');
        $this->assertNull($f2['created_by']);
        $this->assertNotNull((new FileStore())->find($label), 'the shared photo stays');
        $this->assertNotNull((new FileStore())->read($label));
        $this->assertSame(1, $db->table('bottle_photos')->where('bottle_id', $this->c->f2)->countAllResults());
        $this->assertSame(1, $db->table('bottle_holders')->where('bottle_id', $this->c->f2)->where('user_id', $this->c->bob)->countAllResults(), 'bob still holds it');
        $this->assertSame('admin', $db->table('group_members')->where('group_id', $this->c->groupB)->where('user_id', $this->c->bob)->get()->getRowArray()['role']);
    }

    /** A kept bottle goes with its photos once nobody tastes or holds it any more. */
    public function testKeptBottleGoesWhenNobodyUsesItAnyMore(): void
    {
        $label = $this->giveLabel($this->c->f2, $this->c->carol);
        $this->deleteAccount($this->c->carol);
        $bob = $this->token('bob');

        $this->api('DELETE', "tastings/{$this->c->t5}", [], $bob)->assertStatus(204);
        $this->assertSame(1, db_connect()->table('bottles')->where('id', $this->c->f2)->countAllResults(), 'still on bob\'s list');

        $this->api('DELETE', "bottles/{$this->c->f2}/holders/me", [], $bob)->assertStatus(204);
        $this->assertSame(0, db_connect()->table('bottles')->where('id', $this->c->f2)->countAllResults());
        $this->assertNull((new FileStore())->find($label));
        $this->assertSame(0, db_connect()->table('bottle_photos')->countAllResults());
    }

    /** The last tasting going with another account deletion also takes the kept bottle. */
    public function testKeptBottleGoesWithTheLastTastersAccount(): void
    {
        $this->giveLabel($this->c->f2, $this->c->carol);
        $this->deleteAccount($this->c->carol);
        $this->deleteAccount($this->c->bob);

        $this->assertSame(0, db_connect()->table('bottles')->where('id', $this->c->f2)->countAllResults());
        $this->assertSame(0, db_connect()->table('files')->countAllResults());
    }

    /** `php spark cask:cleanup` sweeps unused bottles of deleted accounts; catalog bottles stay. */
    public function testNightlyCleanup(): void
    {
        $orphan = \Tests\Support\Rows::bottle(null, 'Verweesd');
        command('cask:cleanup');

        $db = db_connect();
        $this->assertSame(0, $db->table('bottles')->where('id', $orphan)->countAllResults());
        $this->assertSame(1, $db->table('bottles')->where('id', $this->c->f1)->countAllResults(), 'f1 is approved');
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

    /** Stores a label file for [bottle], owned by [owner]; returns its file id. */
    private function giveLabel(string $bottle, int $owner): string
    {
        $store = new FileStore();
        $id    = Uuid::v4();
        $store->put($id, $owner, TestJpeg::bytes(), 'image/jpeg');
        db_connect()->table('bottles')->where('id', $bottle)->update([
            'label_photo_sha256' => hash('sha256', TestJpeg::bytes()), 'label_photo_file_id' => $store->find($id)['id'],
        ]);

        return $id;
    }

    /** What the core's account deletion does: the app's erasers in order, the account's files, the account row. */
    private function deleteAccount(int $user): void
    {
        foreach (config('WebweaverCore')->accountDataErasers as $class) {
            $eraser = new $class();
            while ($eraser->eraseBatch($user, 'unused', 2) > 0) {
            }
        }
        while ((new FileStore())->deleteUserBatch($user, 2) > 0) {
        }
        db_connect()->table('users')->where('id', $user)->delete();
    }
}
