<?php

namespace Tests\Feature;

use App\Libraries\Snapshot;
use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Tests\Support\Rows;
use Webweaver\Core\Libraries\Uuid;

/** Data down (03-sync.md §5–6): group snapshots, the restore and the changes from my other devices. */
final class SyncDownTest extends ApiTestCase
{
    private Cast $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = Cast::make();
        config('WebweaverCore')->settleSeconds = 0;
    }

    protected function tearDown(): void
    {
        config('WebweaverCore')->settleSeconds = 2;
        parent::tearDown();
    }

    // ------------------------------------------------------------------ snapshots (§5)

    /** Group B for bob: B's tastings with names, and the bottles readable through B. */
    public function testSnapshotOfAGroup(): void
    {
        $snap = $this->expect($this->api('GET', "groups/{$this->c->groupB}/snapshot", [], $this->token('bob')), 200);

        $this->assertSame($this->c->groupB, $snap['group']['id']);
        $this->assertArrayNotHasKey('etag', $snap['group']);
        $this->assertSameSorted([$this->c->t3, $this->c->t5], array_column($snap['tastings'], 'id'));
        $t3 = $this->byId($snap['tastings'], $this->c->t3);
        $this->assertSame('Carol', $t3['displayName']);
        $this->assertSame(['id' => $this->c->f2, 'name' => 'Pending Islay Cask', 'ageYears' => null], $t3['bottle']);
        // f2 tasted in B; carol's f3 and f6 shared with her groups. Not f1 (carol's tasting of it is private).
        $this->assertSameSorted([$this->c->f2, $this->c->f3, $this->c->f6], array_column($snap['bottles'], 'id'));
        $this->assertSame(['Bob'], array_column($this->byId($snap['bottles'], $this->c->f2)['holders'], 'displayName'));
    }

    /** Group A: alice's shared shelf bottle is in it, her private one isn't. */
    public function testSnapshotLeavesOutPrivateBottles(): void
    {
        $snap = $this->expect($this->api('GET', "groups/{$this->c->groupA}/snapshot", [], $this->token('alice')), 200);

        $this->assertSameSorted([$this->c->f1, $this->c->f4], array_column($snap['bottles'], 'id'));
    }

    /** ETag: unchanged → 304; a change in the group → a new one; the group list carries the same ETag. */
    public function testSnapshotEtag(): void
    {
        $bob      = $this->token('bob');
        $response = $this->api('GET', "groups/{$this->c->groupB}/snapshot", [], $bob);
        $etag     = $response->response()->getHeaderLine('ETag');

        $groups = $this->expect($this->api('GET', 'groups', [], $bob), 200)['items'];
        $this->assertSame($etag, $this->byId($groups, $this->c->groupB)['etag']);
        $this->api('GET', "groups/{$this->c->groupB}/snapshot", [], $bob, ['If-None-Match' => $etag])->assertStatus(304);

        $this->api('PUT', "tastings/{$this->c->t5}", [
            'bottleId' => $this->c->f2, 'groupId' => $this->c->groupB, 'scoreHalfSteps' => 2, 'tastedAt' => '2026-11-30T20:00:00Z', 'editedAt' => '2026-12-01T00:00:00.000Z',
        ], $bob)->assertStatus(200);
        $this->api('GET', "groups/{$this->c->groupB}/snapshot", [], $bob, ['If-None-Match' => $etag])->assertStatus(200);
    }

    /** Signed links change every second; the ETag doesn't follow them. */
    public function testEtagIgnoresSignedLinks(): void
    {
        $a = ['bottles' => [['id' => 'x', 'photos' => [['sha256' => 'a', 'url' => 'https://…?exp=1', 'urlExpiresAt' => '1']]]]];
        $b = ['bottles' => [['id' => 'x', 'photos' => [['sha256' => 'a', 'url' => 'https://…?exp=2', 'urlExpiresAt' => '2']]]]];
        $c = ['bottles' => [['id' => 'x', 'photos' => [['sha256' => 'b', 'url' => 'https://…?exp=2', 'urlExpiresAt' => '2']]]]];

        $this->assertSame(Snapshot::etagOf($a), Snapshot::etagOf($b));
        $this->assertNotSame(Snapshot::etagOf($a), Snapshot::etagOf($c));
    }

    // ------------------------------------------------------------------ restore (§6)

    /** My bottles, others' bottles on my list, my tastings; pages that don't repeat or skip. */
    public function testRestoreInPages(): void
    {
        Rows::holder($this->c->f1, $this->c->carol, $this->c->carol);
        $token = $this->token('carol');

        $all    = [];
        $cursor = null;
        $pages  = 0;
        do {
            $page   = $this->expect($this->api('GET', 'me/data', array_filter(['limit' => '2', 'cursor' => $cursor]), $token), 200);
            $all    = array_merge($all, $page['items']);
            $cursor = $page['nextCursor'];
            $pages++;
        } while ($cursor !== null && $pages < 10);

        $bottles  = array_column(array_filter($all, static fn ($i) => $i['type'] === 'bottle'), 'id');
        $tastings = array_column(array_filter($all, static fn ($i) => $i['type'] === 'tasting'), 'id');
        $this->assertSameSorted([$this->c->f2, $this->c->f3, $this->c->f6, $this->c->f1], $bottles, 'her own three and f1 on her list');
        $this->assertSameSorted([$this->c->t3, $this->c->t4], $tastings);
        $this->assertSame(3, $pages);
        $this->assertCount(count(array_unique(array_column($all, 'id'))), $all, 'nothing twice');
    }

    /** Every page size, so a page boundary falls on every switch between kinds once. */
    public function testRestoreWithEveryPageSize(): void
    {
        Rows::holder($this->c->f1, $this->c->carol, $this->c->carol);
        $token = $this->token('carol');
        for ($limit = 1; $limit <= 7; $limit++) {
            $all    = [];
            $cursor = null;
            do {
                $page   = $this->expect($this->api('GET', 'me/data', array_filter(['limit' => (string) $limit, 'cursor' => $cursor]), $token), 200);
                $all    = array_merge($all, array_column($page['items'], 'id'));
                $cursor = $page['nextCursor'];
            } while ($cursor !== null && count($all) < 20);
            $this->assertCount(6, $all, "limit $limit");
            $this->assertCount(6, array_unique($all), "limit $limit");
        }
    }

    public function testRestoreRefusesBadInput(): void
    {
        $token = $this->token('carol');

        $this->expect($this->api('GET', 'me/data', ['limit' => '0'], $token), 422);
        $this->expect($this->api('GET', 'me/data', ['limit' => '501'], $token), 422);
        $this->expect($this->api('GET', 'me/data', ['cursor' => 'nonsense'], $token), 422);
    }

    // ------------------------------------------------------------------ changes from my other devices (§6)

    public function testChangesFromMyOtherDevices(): void
    {
        $alice = $this->token('alice');

        $first = $this->expect($this->api('GET', 'me/changes', [], $alice), 200);
        $this->assertSameSorted([$this->c->f4, $this->c->f5, $this->c->t1], array_column($first['items'], 'id'));
        $this->assertFalse($first['more']);

        $this->expect($this->api('GET', 'me/changes', ['since' => $first['cursor']], $alice), 200)['items'] === []
            ?: $this->fail('nothing new yet');

        // An edit and a delete on another device.
        $this->api('PUT', "bottles/{$this->c->f4}", ['name' => 'Hernoemd', 'editedAt' => '2026-12-01T00:00:00.000Z'], $alice)->assertStatus(200);
        $this->api('DELETE', "tastings/{$this->c->t1}", [], $alice)->assertStatus(204);

        $next = $this->expect($this->api('GET', 'me/changes', ['since' => $first['cursor']], $alice), 200);
        $this->assertSame([
            ['bottle', $this->c->f4, 'Hernoemd', null],
            ['tasting', $this->c->t1, null, true],
        ], array_map(static fn ($i) => [$i['type'], $i['id'], $i['name'] ?? null, $i['deleted'] ?? null], $next['items']));
    }

    public function testAnUnreadableCursorRestores(): void
    {
        $this->assertSame('reset_required', $this->expect($this->api('GET', 'me/changes', ['since' => 'nonsense'], $this->token('alice')), 410)['error']);
    }

    /** An uploaded photo moves the bottle in the feed, so my other devices fetch it. */
    public function testUploadMovesTheBottle(): void
    {
        $dave = $this->token('dave');
        $id   = Uuid::v4();
        $this->api('PUT', "bottles/{$id}", ['name' => 'X', 'editedAt' => '2026-11-30T10:00:00.000Z', 'labelPhoto' => ['sha256' => hash('sha256', \Tests\Support\TestJpeg::bytes())]], $dave);
        $cursor = $this->expect($this->api('GET', 'me/changes', [], $dave), 200)['cursor'];

        $this->upload("bottles/{$id}/label/file", \Tests\Support\TestJpeg::bytes(), $dave)->assertStatus(204);

        $items = $this->expect($this->api('GET', 'me/changes', ['since' => $cursor], $dave), 200)['items'];
        $this->assertSame([$id], array_column($items, 'id'));
        $this->assertNotNull($items[0]['labelPhoto']['url']);
    }

    // ------------------------------------------------------------------ helpers

    private function token(string $name): string
    {
        return $this->tokenFor($this->c->users()[$name]);
    }

    private function byId(array $items, string $id): array
    {
        foreach ($items as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        $this->fail("$id not in the list");
    }

    private function assertSameSorted(array $expected, array $actual, string $message = ''): void
    {
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual, $message);
    }
}
