<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;
use Tests\Support\Cast;
use Tests\Support\Rows;
use Tests\Support\TestJpeg;
use Webweaver\Core\Libraries\Uuid;

/** Bottles over HTTP (02-api.md §5; 03-sync.md §3–4, §7–8; R-BOT, R-PHO, R-FIL, R-HOL). Isolation: IsolationTest. */
final class BottlesTest extends ApiTestCase
{
    /** Later than the cast's rows (edited 30 Nov 12:00), so edits of them aren't stale. */
    private const LATER = '2026-12-01T09:00:00.000Z';

    private Cast $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = Cast::make();
    }

    // ------------------------------------------------------------------ PUT: fields and sync

    public function testCreateABottle(): void
    {
        $id   = Uuid::v4();
        $body = $this->expect($this->putBottle('dave', $id, $this->lasanta()), 201);

        $b = $body['bottle'];
        $this->assertSame('Lasanta', $b['name']);
        $this->assertNull($b['brand'], 'empty text becomes null');
        $this->assertSame(['Sherry Cask'], $b['caskTypes']);
        $this->assertSame(12, $b['ageYears']);
        $this->assertEquals(43.0, $b['abv']);
        $this->assertSame('Vol & Rond', $b['flavorProfile']);
        $this->assertSame('pending', $b['status']);
        $this->assertSame('groups', $b['visibility']);
        $this->assertSame('Dave', $b['createdBy']['displayName']);
        $this->assertSame([], $b['externalIds']);
        $this->assertStringContainsString('"externalIds": {}', (string) $this->api('GET', "bottles/{$id}", [], $this->token('dave'))->getJSON(), 'an object, not a list');
        $this->assertSame('2026-11-30T10:00:00.000Z', $b['editedAt']);
        $this->assertSame([], $body['upload']);
        $this->assertSame([], $body['ignored']);

        // The same PUT again: the same result, 200.
        $again = $this->expect($this->putBottle('dave', $id, $this->lasanta()), 200);
        $this->assertSame('Lasanta', $again['bottle']['name']);
        $this->assertArrayNotHasKey('stale', $again);
    }

    /** R-BOT-2: status, creator, catalog fields come from the server, whatever the phone sends. */
    public function testServerFieldsCannotBeSent(): void
    {
        $id = Uuid::v4();
        $b  = $this->expect($this->putBottle('dave', $id, $this->lasanta([
            'status' => 'approved', 'createdBy' => $this->c->alice, 'guidePriceEur' => 1.0, 'externalIds' => ['whiskybase' => '1'],
        ])), 201)['bottle'];

        $this->assertSame('pending', $b['status']);
        $this->assertSame('Dave', $b['createdBy']['displayName']);
        $this->assertNull($b['guidePriceEur']);
        $this->assertSame([], $b['externalIds']);
    }

    /** 03-sync.md §4: the newest edit wins by editedAt; an older one changes nothing and answers stale. */
    public function testNewestEditWins(): void
    {
        $id = Uuid::v4();
        $this->putBottle('dave', $id, $this->lasanta(['editedAt' => '2026-11-30T10:00:00.000Z']));
        $this->expect($this->putBottle('dave', $id, $this->lasanta(['name' => 'Nieuwer', 'editedAt' => '2026-11-30T11:00:00.000Z'])), 200);

        $stale = $this->expect($this->putBottle('dave', $id, $this->lasanta(['name' => 'Ouder', 'editedAt' => '2026-11-30T10:30:00.000Z', 'labelPhoto' => ['sha256' => str_repeat('b', 64)]])), 200);

        $this->assertTrue($stale['stale']);
        $this->assertSame('Nieuwer', $stale['bottle']['name']);
        $this->assertNull($stale['bottle']['labelPhoto'], 'a stale write changes nothing, also not the photos');
    }

    public function testDeletedStaysDeleted(): void
    {
        $id = Uuid::v4();
        $this->putBottle('dave', $id, $this->lasanta());
        $this->expect($this->api('DELETE', "bottles/{$id}", [], $this->token('dave')), 200);

        $this->assertSame('gone', $this->expect($this->putBottle('dave', $id, $this->lasanta(['editedAt' => '2027-01-01T00:00:00.000Z'])), 410)['error']);
    }

    /** R-BOT-3: not pending any more → bottle_locked. */
    public function testApprovedBottleIsLocked(): void
    {
        db_connect()->table('bottles')->where('id', $this->c->f3)->update(['status' => 'approved']);

        $this->assertSame('bottle_locked', $this->expect($this->putBottle('carol', $this->c->f3, $this->lasanta(['editedAt' => self::LATER])), 403)['error']);
    }

    public function testInvalidFields(): void
    {
        $bad = [
            'name' => '', 'brand' => str_repeat('x', 101), 'ageYears' => 101, 'vintage' => 1700, 'abv' => 43.25,
            'volumeCl' => 0, 'founded' => '1843', 'flavorProfile' => 'Zoet & Zacht', 'visibility' => 'public',
            'website' => 'javascript:alert(1)', 'caskTypes' => [str_repeat('x', 61)], 'peated' => 'yes',
        ];
        $fields = $this->expect($this->putBottle('dave', Uuid::v4(), $this->lasanta($bad)), 422)['fields'];

        $this->assertEqualsCanonicalizing(array_keys($bad), array_keys($fields));
        $this->assertArrayHasKey('editedAt', $this->expect($this->putBottle('dave', Uuid::v4(), ['name' => 'X']), 422)['fields']);
        $this->assertArrayHasKey('photos', $this->expect($this->putBottle('dave', Uuid::v4(), $this->lasanta(['photos' => array_fill(0, 6, $this->photo())])), 422)['fields']);
    }

    // ------------------------------------------------------------------ photos and files

    /** 03-sync.md §3: the answer asks for the files it doesn't have; each is sent once, then never again. */
    public function testPhotosAreSentOnce(): void
    {
        $id    = Uuid::v4();
        $back  = $this->photo('back');
        $box   = ['sha256' => hash('sha256', TestJpeg::other())] + $this->photo('box');
        $body  = $this->lasanta(['labelPhoto' => ['sha256' => hash('sha256', TestJpeg::bytes())], 'photos' => [$back, $box]]);
        $token = $this->token('dave');

        $this->assertSame(['label', $back['id'], $box['id']], $this->expect($this->putBottle('dave', $id, $body), 201)['upload']);

        $this->upload("bottles/{$id}/label/file", TestJpeg::bytes(), $token)->assertStatus(204);
        $this->assertSame([$back['id'], $box['id']], $this->expect($this->putBottle('dave', $id, $body), 200)['upload'], 'interrupted: only what\'s missing');

        $this->expect($this->upload("bottles/{$id}/photos/{$back['id']}/file", TestJpeg::bytes(), $token), 204);
        $this->upload("bottles/{$id}/photos/{$box['id']}/file", TestJpeg::other(), $token)->assertStatus(204);
        $this->assertSame([], $this->expect($this->putBottle('dave', $id, $body), 200)['upload']);

        // The signed link works without a token and gives the file (R-FIL-1).
        $bottle = $this->expect($this->api('GET', "bottles/{$id}", [], $token), 200)['bottle'];
        $this->assertSame(['back', 'box'], array_column($bottle['photos'], 'kind'));
        $file = $this->api('GET', substr($bottle['photos'][1]['url'], strlen('http://localhost/v1/')));
        $file->assertStatus(200);
        $this->assertSame(TestJpeg::other(), $file->response()->getBody());
    }

    /** A new SHA-256 asks for the file again; a photo left out goes with its file. */
    public function testChangedAndRemovedPhotos(): void
    {
        $id    = Uuid::v4();
        $back  = $this->photo('back');
        $box   = $this->photo('box');
        $token = $this->token('dave');
        $this->putBottle('dave', $id, $this->lasanta(['photos' => [$back, $box]]));
        $this->upload("bottles/{$id}/photos/{$back['id']}/file", TestJpeg::bytes(), $token);
        $this->upload("bottles/{$id}/photos/{$box['id']}/file", TestJpeg::bytes(), $token);
        $this->assertSame(2, db_connect()->table('files')->countAllResults());

        $back['sha256'] = hash('sha256', TestJpeg::other());
        $body           = $this->expect($this->putBottle('dave', $id, $this->lasanta(['photos' => [$back], 'editedAt' => '2026-11-30T12:00:00.000Z'])), 200);

        $this->assertSame([$back['id']], $body['upload']);
        $this->assertSame(0, db_connect()->table('files')->countAllResults(), 'the changed one\'s file and the removed one\'s file are gone');
        $this->assertSame(0, db_connect()->table('bottle_photos')->where('id', $box['id'])->countAllResults());
    }

    public function testFileMustMatchTheManifest(): void
    {
        $id    = Uuid::v4();
        $token = $this->token('dave');
        $this->putBottle('dave', $id, $this->lasanta(['labelPhoto' => ['sha256' => hash('sha256', TestJpeg::bytes())]]));

        $this->assertSame('hash_mismatch', $this->expect($this->upload("bottles/{$id}/label/file", TestJpeg::other(), $token), 422)['error'], 'not the announced photo');
        $this->assertSame('hash_mismatch', $this->expect($this->upload("bottles/{$id}/label/file", TestJpeg::bytes(), $token, str_repeat('0', 64)), 422)['error'], 'damaged on the way');
        $this->assertSame('invalid_file', $this->expect($this->upload("bottles/{$id}/label/file", '<?php echo 1;', $token), 422)['error']);
        $this->assertSame('not_found', $this->expect($this->upload("bottles/{$id}/photos/" . Uuid::v4() . '/file', TestJpeg::bytes(), $token), 404)['error'], 'not in the manifest');

        // Without an announced label there is nothing to upload.
        $other = Uuid::v4();
        $this->putBottle('dave', $other, $this->lasanta());
        $this->assertSame('hash_mismatch', $this->expect($this->upload("bottles/{$other}/label/file", TestJpeg::bytes(), $token), 422)['error']);
    }

    /** R-FIL-2: only the creator, while pending. */
    public function testOnlyTheCreatorUploads(): void
    {
        db_connect()->table('bottles')->where('id', $this->c->f2)->update(['label_photo_sha256' => hash('sha256', TestJpeg::bytes())]);

        $this->assertSame('not_allowed', $this->expect($this->upload("bottles/{$this->c->f2}/label/file", TestJpeg::bytes(), $this->token('bob')), 403)['error']);
        $this->upload("bottles/{$this->c->f2}/label/file", TestJpeg::bytes(), $this->token('carol'))->assertStatus(204);

        db_connect()->table('bottles')->where('id', $this->c->f2)->update(['status' => 'approved']);
        $this->assertSame('bottle_locked', $this->expect($this->upload("bottles/{$this->c->f2}/label/file", TestJpeg::bytes(), $this->token('carol')), 403)['error']);
    }

    /** A photo id of another bottle can't be taken over. */
    public function testPhotoIdOfAnotherBottle(): void
    {
        $photo = ['id' => $this->c->f2Photo, 'kind' => 'back', 'text' => null, 'sha256' => str_repeat('a', 64)];

        $this->assertSame('id_taken', $this->expect($this->putBottle('dave', Uuid::v4(), $this->lasanta(['photos' => [$photo]])), 409)['error']);
        $this->assertSame($this->c->f2, db_connect()->table('bottle_photos')->where('id', $this->c->f2Photo)->get()->getRowArray()['bottle_id']);
    }

    // ------------------------------------------------------------------ holders

    /** 03-sync.md §3, R-HOL-2: holders I may not set are skipped and listed, not refused. */
    public function testHoldersInThePut(): void
    {
        $bob   = $this->publicId($this->c->bob);
        $alice = $this->publicId($this->c->alice);
        $dave  = $this->publicId($this->c->dave);

        $body = $this->expect($this->putBottle('carol', $this->c->f6, $this->lasanta(['holders' => [$bob, $alice, $dave, Uuid::v4()], 'editedAt' => self::LATER])), 200);

        $this->assertCount(3, $body['ignored']);
        $this->assertContains($alice, $body['ignored']);
        $this->assertSame([$bob], array_column($body['bottle']['holders'], 'userId'));
    }

    /** Holders I added and no longer list go; those someone else added stay. */
    public function testHoldersOthersAddedStay(): void
    {
        $bob = $this->publicId($this->c->bob);
        // bob holds f2, added by carol (cast); bob also puts himself on f6.
        $this->api('PUT', "bottles/{$this->c->f6}/holders/me", [], $this->token('bob'))->assertStatus(204);

        $this->putBottle('carol', $this->c->f2, $this->lasanta(['holders' => [], 'editedAt' => self::LATER]));
        $this->putBottle('carol', $this->c->f6, $this->lasanta(['holders' => [], 'editedAt' => self::LATER]));

        $db = db_connect();
        $this->assertSame(0, $db->table('bottle_holders')->where('bottle_id', $this->c->f2)->countAllResults(), 'carol had added bob on f2');
        $this->assertSame(1, $db->table('bottle_holders')->where('bottle_id', $this->c->f6)->where('user_id', $this->c->bob)->countAllResults(), 'bob added himself on f6');
        $this->assertSame([$bob], array_column($this->expect($this->api('GET', "bottles/{$this->c->f6}", [], $this->token('bob')), 200)['bottle']['holders'], 'userId'));
    }

    /** "Zet op mijn lijst" and off it again (R-HOL-2, R-HOL-3). */
    public function testOnMyList(): void
    {
        $bob = $this->token('bob');

        $this->api('PUT', "bottles/{$this->c->f4}/holders/me", [], $bob)->assertStatus(204);
        $this->api('PUT', "bottles/{$this->c->f4}/holders/me", [], $bob)->assertStatus(204);
        $this->assertSame(1, db_connect()->table('bottle_holders')->where('bottle_id', $this->c->f4)->countAllResults());

        $this->api('DELETE', "bottles/{$this->c->f4}/holders/me", [], $bob)->assertStatus(204);
        $this->api('DELETE', "bottles/{$this->c->f4}/holders/me", [], $bob)->assertStatus(204);
        $this->assertSame(0, db_connect()->table('bottle_holders')->where('bottle_id', $this->c->f4)->countAllResults());
    }

    // ------------------------------------------------------------------ reads

    public function testSearch(): void
    {
        db_connect()->table('bottles')->where('id', $this->c->f1)->update(['barcode' => '5010494195286']);

        $this->assertSame(['Alice Shelf Bottle', 'Carol Shelf Bottle'], $this->names($this->search('bob', 'Shelf')));
        $this->assertSame([], $this->names($this->search('alice', 'Alice')), 'not my own bottles');
        $this->assertSame(['Approved Single Malt 12'], $this->names($this->search('dave', '5010494195286')));
        $this->assertSame([], $this->names($this->search('dave', '501049')), 'barcodes only exactly');
        $this->assertSame([], $this->names($this->search('dave', '%e')), 'a wildcard is a plain character');
        $this->assertSame([], $this->names($this->search('dave', '__')));
        db_connect()->table('bottles')->where('id', $this->c->f1)->update(['name' => 'Talisker 100% Proof']);
        $this->assertSame(['Talisker 100% Proof'], $this->names($this->search('dave', '0% p')), 'and still found as text');
        $this->expect($this->api('GET', 'bottles', ['q' => 'x'], $this->token('dave')), 422);
    }

    // ------------------------------------------------------------------ delete (R-BOT-5)

    public function testDeleteAnUntastedBottle(): void
    {
        $id    = Uuid::v4();
        $token = $this->token('dave');
        $this->putBottle('dave', $id, $this->lasanta(['labelPhoto' => ['sha256' => hash('sha256', TestJpeg::bytes())]]));
        $this->upload("bottles/{$id}/label/file", TestJpeg::bytes(), $token);

        $this->assertSame('deleted', $this->expect($this->api('DELETE', "bottles/{$id}", [], $token), 200)['result']);

        $db = db_connect();
        $this->assertSame(0, $db->table('bottles')->where('id', $id)->countAllResults());
        $this->assertSame(1, $db->table('sync_tombstones')->where('id', $id)->where('type', 'bottle')->countAllResults());
        $this->assertSame(0, $db->table('files')->countAllResults(), 'files go with it');
        $this->api('DELETE', "bottles/{$id}", [], $token)->assertStatus(204);
    }

    /** My tastings go first; others' tastings keep the bottle, without me on its list. */
    public function testDeleteATastedBottle(): void
    {
        Rows::holder($this->c->f2, $this->c->carol, $this->c->carol);

        $this->assertSame('keptForOthers', $this->expect($this->api('DELETE', "bottles/{$this->c->f2}", [], $this->token('carol')), 200)['result']);

        $db = db_connect();
        $this->assertSame(1, $db->table('bottles')->where('id', $this->c->f2)->countAllResults());
        $this->assertSame(0, $db->table('tastings')->where('id', $this->c->t3)->countAllResults(), 'her t3 went');
        $this->assertSame(1, $db->table('sync_tombstones')->where('id', $this->c->t3)->countAllResults());
        $this->assertSame(1, $db->table('tastings')->where('id', $this->c->t5)->countAllResults(), 'bob\'s t5 stays');
        $this->assertSame(0, $db->table('bottle_holders')->where('bottle_id', $this->c->f2)->where('user_id', $this->c->carol)->countAllResults());

        // Once bob's tasting is gone too, she can delete it.
        $this->api('DELETE', "tastings/{$this->c->t5}", [], $this->token('bob'))->assertStatus(204);
        $this->assertSame('deleted', $this->expect($this->api('DELETE', "bottles/{$this->c->f2}", [], $this->token('carol')), 200)['result']);
    }

    // ------------------------------------------------------------------ helpers

    private function putBottle(string $who, string $id, array $body): \CodeIgniter\Test\TestResponse
    {
        return $this->api('PUT', "bottles/{$id}", $body, $this->token($who));
    }

    private function lasanta(array $over = []): array
    {
        return $over + [
            'name' => '  Lasanta ', 'brand' => '', 'kind' => 'Single Malt', 'caskTypes' => ['Sherry Cask', ' '],
            'ageYears' => 12, 'abv' => 43, 'volumeCl' => 70.0, 'flavorProfile' => 'Vol & Rond', 'peated' => false,
            'editedAt' => '2026-11-30T10:00:00.000Z', 'holders' => [], 'labelPhoto' => null, 'photos' => [],
        ];
    }

    private function photo(string $kind = 'back'): array
    {
        return ['id' => Uuid::v4(), 'kind' => $kind, 'text' => 'Matured in sherry casks', 'sha256' => hash('sha256', TestJpeg::bytes())];
    }

    private function search(string $who, string $q): array
    {
        return $this->expect($this->api('GET', 'bottles', ['q' => $q], $this->token($who)), 200)['items'];
    }

    private function names(array $bottles): array
    {
        return array_column($bottles, 'name');
    }

    private function token(string $name): string
    {
        return $this->tokenFor($this->c->users()[$name]);
    }

    private function publicId(int $user): string
    {
        return db_connect()->table('users')->select('public_id')->where('id', $user)->get()->getRowArray()['public_id'];
    }
}
