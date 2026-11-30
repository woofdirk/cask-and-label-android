<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use Webweaver\Core\Libraries\Files\FileStore;
use Webweaver\Core\Libraries\Sync\EditTime;
use Webweaver\Core\Libraries\Sync\SyncTable;
use Webweaver\Core\Libraries\Uuid;

/**
 * Bottles for one account (docs/spec/01-rights.md R-BOT, R-PHO, R-FIL, R-HOL; 02-api.md §5; 03-sync.md §3–4, §8).
 *
 * A `PUT` is one item of the phone's queue: the full bottle, my holders and the photo manifest. The fields go through
 * the core's SyncTable (newest `editedAt` wins, deleted ids stay deleted); holders and photos follow only when the
 * write wasn't stale. Files are uploaded afterwards, one call each, for what the answer lists in `upload`.
 *
 * Photo files are the core's private files, under ids the server picks (gap G-4); a new file gets a new id and the
 * old one is deleted.
 */
final class Bottles
{
    public const LABEL = 'label';

    private readonly BaseConnection $db;
    private readonly SyncTable $table;

    public function __construct(private readonly Visibility $v)
    {
        $this->db    = db_connect();
        $this->table = new SyncTable('bottles', 'bottle', 'created_by');
    }

    // ------------------------------------------------------------------ writes

    /**
     * `PUT /bottles/{id}`. [fields] are checked columns (Input::bottle), [holders] user UUIDs, [label] the label's
     * SHA-256 or null, [photos] checked `{id, kind, text, sha256}`.
     *
     * @return array{status: int, body: array}
     *
     * @throws Failure 403 bottle_locked, 409 id_taken, 410 gone
     */
    public function put(string $id, string $editedAt, array $fields, array $holders, ?string $label, array $photos): array
    {
        $existing = $this->db->table('bottles')->where('id', $id)->get()->getRowArray();
        if ($existing !== null && (int) $existing['created_by'] === $this->v->userId && $existing['status'] !== 'pending') {
            throw new Failure(403, 'bottle_locked');
        }
        $this->checkPhotoIds($id, $photos);

        $result = $this->table->put($id, $this->v->userId, $editedAt, $fields);
        switch ($result['result']) {
            case SyncTable::GONE:
                throw new Failure(410, 'gone');
            case SyncTable::ID_TAKEN:
                throw new Failure(409, 'id_taken');
            case SyncTable::STALE:
                return ['status' => 200, 'body' => ['bottle' => $this->json($result['row']), 'upload' => $this->missingFiles($id), 'ignored' => [], 'stale' => true]];
        }

        $ignored = Transaction::run(function () use ($id, $holders, $label, $photos): array {
            $ignored = $this->setMyHolders($id, $holders);
            $this->setLabel($id, $label);
            $this->setPhotos($id, $photos);

            return $ignored;
        });
        $row = $this->db->table('bottles')->where('id', $id)->get()->getRowArray();

        return [
            'status' => $result['result'] === SyncTable::CREATED ? 201 : 200,
            'body'   => ['bottle' => $this->json($row), 'upload' => $this->missingFiles($id), 'ignored' => $ignored],
        ];
    }

    /**
     * `DELETE /bottles/{id}`: my tastings of it go first, then the bottle if R-BOT-5 allows (with its photos and
     * files), else it stays for others' tastings, without me on its list. Null when it's missing or not readable.
     */
    public function delete(string $id): ?string
    {
        $bottle = $this->find($id);
        if ($bottle === null) {
            return null;
        }
        $tastings = new SyncTable('tastings', 'tasting');
        foreach (array_column($this->db->table('tastings')->select('id')->where('bottle_id', $id)
            ->where('user_id', $this->v->userId)->get()->getResultArray(), 'id') as $tastingId) {
            $tastings->delete($tastingId, $this->v->userId);
        }

        $bottle = $this->find($id) ?? $bottle;
        if ($this->v->canDeleteBottle($bottle)) {
            $files = self::filesOf($id);
            $this->table->delete($id, $this->v->userId);
            $store = new FileStore();
            foreach ($files as $fileId) {
                $store->delete($fileId);
            }

            return 'deleted';
        }
        $this->db->table('bottle_holders')->where('bottle_id', $id)->where('user_id', $this->v->userId)->delete();
        self::removeIfOrphaned($id);

        return 'keptForOthers';
    }

    /**
     * `PUT /bottles/{id}/holders/me`: "Zet op mijn lijst" (R-HOL-2).
     *
     * @throws Failure 404
     */
    public function holdMe(string $id): void
    {
        if (! Uuid::isValid($id) || ! $this->v->canAddHolder($id, $this->v->userId)) {
            throw Failure::notFound();
        }
        $this->db->table('bottle_holders')->ignore(true)->insert([
            'bottle_id' => $id, 'user_id' => $this->v->userId, 'added_by' => $this->v->userId, 'created_at' => EditTime::serverNow(),
        ]);
    }

    /** `DELETE /bottles/{id}/holders/me` (R-HOL-3: I'm the holder). Nothing to remove is fine too. */
    public function unholdMe(string $id): void
    {
        $this->db->table('bottle_holders')->where('bottle_id', $id)->where('user_id', $this->v->userId)->delete();
        if ($this->db->affectedRows() > 0) {
            self::removeIfOrphaned($id);
        }
    }

    /**
     * `PUT /bottles/{id}/label/file` or `…/photos/{photoId}/file` ([photoId] null = the label): R-FIL-2, R-FIL-3. The
     * file must be the one announced in the bottle's manifest (`422 hash_mismatch`).
     *
     * @throws Failure 404, 403 not_allowed, 403 bottle_locked, 422 hash_mismatch
     */
    public function storeFile(string $id, ?string $photoId, string $bytes, string $contentType): void
    {
        $bottle = $this->find($id);
        if ($bottle === null) {
            throw Failure::notFound();
        }
        if ((int) $bottle['created_by'] !== $this->v->userId) {
            throw new Failure(403, 'not_allowed');
        }
        if (! $this->v->canChangeBottle($bottle)) {
            throw new Failure(403, 'bottle_locked');
        }
        if ($photoId === null) {
            [$table, $where, $announced, $oldFile] = ['bottles', ['id' => $id], $bottle['label_photo_sha256'], $bottle['label_photo_file_id']];
            $column                                = 'label_photo_file_id';
        } else {
            $photo = Uuid::isValid($photoId) ? $this->db->table('bottle_photos')->where('id', $photoId)->where('bottle_id', $id)->get()->getRowArray() : null;
            if ($photo === null) {
                throw Failure::notFound();
            }
            [$table, $where, $announced, $oldFile] = ['bottle_photos', ['id' => $photoId], $photo['sha256'], $photo['file_id']];
            $column                                = 'file_id';
        }
        if ($announced === null || ! hash_equals($announced, hash('sha256', $bytes))) {
            throw new Failure(422, 'hash_mismatch');
        }

        $store  = new FileStore();
        $fileId = Uuid::v4();
        $store->put($fileId, $this->v->userId, $bytes, $contentType);
        $fileRow = $store->find($fileId);
        $this->db->table($table)->where($where)->update([$column => $fileRow['id']]);
        // My other devices learn there's a file to fetch (03-sync.md §6).
        $this->db->table('bottles')->where('id', $id)->update(['updated_at' => EditTime::serverNow()]);
        if ($oldFile !== null) {
            $this->deleteFileById((int) $oldFile);
        }
    }

    /**
     * A bottle that lost its creator (account deleted) lives on only for others: while someone's tasting refers to it
     * or someone has it on their list. When neither is left, it goes with its photos (03-sync.md §7). Catalog
     * bottles (`approved`) always stay. Called after each tasting delete; `php spark cask:cleanup` sweeps the rest.
     * True when it was removed.
     */
    public static function removeIfOrphaned(string $bottleId): bool
    {
        $db    = db_connect();
        $files = Transaction::run(static function () use ($db, $bottleId): ?array {
            $row = $db->query('SELECT id FROM bottles WHERE id = ? AND created_by IS NULL AND status = ? FOR UPDATE', [$bottleId, 'pending'])->getRowArray();
            if ($row === null
                || $db->table('tastings')->where('bottle_id', $bottleId)->countAllResults() > 0
                || $db->table('bottle_holders')->where('bottle_id', $bottleId)->countAllResults() > 0) {
                return null;
            }
            $files = self::filesOf($bottleId);
            $db->table('bottles')->where('id', $bottleId)->delete();

            return $files;
        });
        if ($files === null) {
            return false;
        }
        $store = new FileStore();
        foreach ($files as $fileId) {
            $store->delete($fileId);
        }

        return true;
    }

    /** @return list<string> the public ids of a bottle's files (label and photos) */
    public static function filesOf(string $bottleId): array
    {
        $db = db_connect();

        return array_merge(
            array_column($db->table('bottles b')->select('f.public_id')->join('files f', 'f.id = b.label_photo_file_id')
                ->where('b.id', $bottleId)->get()->getResultArray(), 'public_id'),
            array_column($db->table('bottle_photos ph')->select('f.public_id')->join('files f', 'f.id = ph.file_id')
                ->where('ph.bottle_id', $bottleId)->get()->getResultArray(), 'public_id'),
        );
    }

    // ------------------------------------------------------------------ reads

    /** A bottle I may read (R-BOT-1), as in the answers; null otherwise. */
    public function get(string $id): ?array
    {
        $row = $this->find($id);

        return $row === null ? null : $this->json($row);
    }

    /**
     * `GET /bottles?q=`: others' bottles I may read, by name, brand or distillery, or an exact barcode. At most 50, by
     * name.
     */
    public function search(string $q): array
    {
        // CodeIgniter adds `ESCAPE '!'` but leaves % and _ in the value as wildcards: escape them here.
        $like = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q);
        $rows = $this->v->bottles()
            ->groupStart()->where('b.created_by IS NULL', null, false)->orWhere('b.created_by !=', $this->v->userId)->groupEnd()
            ->groupStart()->like('b.name', $like)->orLike('b.brand', $like)->orLike('b.distillery', $like)->orWhere('b.barcode', $q)->groupEnd()
            ->orderBy('b.name')->orderBy('b.id')->limit(50)->get()->getResultArray();

        return array_map($this->json(...), $rows);
    }

    /** A bottle row I may read, or null. */
    public function find(string $id): ?array
    {
        return Uuid::isValid($id) ? $this->v->bottles()->select('b.*')->where('b.id', $id)->get()->getRowArray() : null;
    }

    /** The bottle as in the answers: holders I may see (R-HOL-1), photos with signed links (R-FIL-1). */
    public function json(array $row): array
    {
        $store   = new FileStore();
        $creator = $row['created_by'] === null ? null : $this->db->table('users u')->select('u.public_id, p.display_name')
            ->join('profiles p', 'p.user_id = u.id', 'left')->where('u.id', $row['created_by'])->get()->getRowArray();
        $holders = $this->v->holders()->select('hu.public_id AS user_id, hp.display_name, au.public_id AS added_by')
            ->join('users hu', 'hu.id = h.user_id')
            ->join('profiles hp', 'hp.user_id = h.user_id', 'left')
            ->join('users au', 'au.id = h.added_by', 'left')
            ->where('h.bottle_id', $row['id'])->orderBy('h.created_at')->orderBy('h.user_id')->get()->getResultArray();
        $photos = $this->db->table('bottle_photos ph')->select('ph.*, f.public_id AS file_public_id')
            ->join('files f', 'f.id = ph.file_id', 'left')
            ->where('ph.bottle_id', $row['id'])->orderBy('ph.position')->get()->getResultArray();
        $label = $row['label_photo_file_id'] === null ? null
            : $this->db->table('files')->select('public_id')->where('id', $row['label_photo_file_id'])->get()->getRowArray();

        return [
            'id'            => $row['id'],
            'name'          => $row['name'],
            'brand'         => $row['brand'],
            'distillery'    => $row['distillery'],
            'kind'          => $row['kind'],
            'country'       => $row['country'],
            'region'        => $row['region'],
            'ageYears'      => self::intOrNull($row['age_years']),
            'vintage'       => self::intOrNull($row['vintage']),
            'abv'           => self::floatOrNull($row['abv']),
            'volumeCl'      => self::floatOrNull($row['volume_cl']),
            'caskTypes'     => json_decode($row['cask_types'], true),
            'caskDetails'   => json_decode($row['cask_details'], true),
            'features'      => json_decode($row['features'], true),
            'peated'        => $row['peated'] === null ? null : (bool) $row['peated'],
            'flavorProfile' => $row['flavor_profile'],
            'flavorWords'   => json_decode($row['flavor_words'], true),
            'description'   => $row['description'],
            'barcode'       => $row['barcode'],
            'labelText'     => $row['label_text'],
            'place'         => $row['place'],
            'founded'       => self::intOrNull($row['founded']),
            'owner'         => $row['owner'],
            'website'       => $row['website'],
            'articleUrl'    => $row['article_url'],
            'sources'       => json_decode($row['sources'], true),
            'externalIds'   => (object) ($row['external_ids'] === null ? [] : json_decode($row['external_ids'], true)),
            'guidePriceEur' => self::floatOrNull($row['guide_price_eur']),
            'status'        => $row['status'],
            'visibility'    => $row['visibility'],
            'createdBy'     => $creator === null ? null : ['userId' => $creator['public_id'], 'displayName' => $creator['display_name']],
            'holders'       => array_map(static fn (array $h) => [
                'userId' => $h['user_id'], 'displayName' => $h['display_name'], 'addedBy' => $h['added_by'],
            ], $holders),
            'labelPhoto'    => $row['label_photo_sha256'] === null ? null
                : ['sha256' => $row['label_photo_sha256']] + self::link($store, $label['public_id'] ?? null),
            'photos'        => array_map(static fn (array $p) => [
                'id' => $p['id'], 'kind' => $p['kind'], 'text' => $p['text'], 'sha256' => $p['sha256'],
            ] + self::link($store, $p['file_public_id']), $photos),
            'createdAt'     => EditTime::iso($row['created_at']),
            'updatedAt'     => EditTime::iso($row['updated_at']),
            'editedAt'      => EditTime::iso($row['edited_at']),
        ];
    }

    // ------------------------------------------------------------------ holders, label, photos

    /**
     * Holders I set (03-sync.md §3): add the missing ones, remove the ones I added that aren't listed. Holders others
     * added stay. One that isn't allowed (R-HOL-2) or unknown is skipped and listed in `ignored`.
     *
     * @param list<string> $holders user UUIDs
     *
     * @return list<string> the ignored ones
     */
    private function setMyHolders(string $bottleId, array $holders): array
    {
        $numbers = [];
        if ($holders !== []) {
            foreach ($this->db->table('users')->select('id, public_id')->whereIn('public_id', $holders)->get()->getResultArray() as $u) {
                $numbers[$u['public_id']] = (int) $u['id'];
            }
        }
        $ignored = [];
        $keep    = [];
        foreach ($holders as $publicId) {
            $user = $numbers[$publicId] ?? null;
            if ($user === null || ! $this->v->canAddHolder($bottleId, $user)) {
                $ignored[] = $publicId;

                continue;
            }
            $keep[] = $user;
            $this->db->table('bottle_holders')->ignore(true)->insert([
                'bottle_id' => $bottleId, 'user_id' => $user, 'added_by' => $this->v->userId, 'created_at' => EditTime::serverNow(),
            ]);
        }
        $gone = $this->db->table('bottle_holders')->where('bottle_id', $bottleId)->where('added_by', $this->v->userId);
        if ($keep !== []) {
            $gone->whereNotIn('user_id', $keep);
        }
        $gone->delete();

        return $ignored;
    }

    /** The label's announced SHA-256; a different one (or none) drops the stored file. */
    private function setLabel(string $bottleId, ?string $sha256): void
    {
        $row = $this->db->table('bottles')->select('label_photo_sha256, label_photo_file_id')->where('id', $bottleId)->get()->getRowArray();
        if ($row['label_photo_sha256'] === $sha256) {
            return;
        }
        $this->db->table('bottles')->where('id', $bottleId)->update(['label_photo_sha256' => $sha256, 'label_photo_file_id' => null]);
        if ($row['label_photo_file_id'] !== null) {
            $this->deleteFileById((int) $row['label_photo_file_id']);
        }
    }

    /**
     * The back and box photos: create or change the listed ones (a new SHA-256 drops the stored file), delete the
     * rest with their files.
     *
     * @param list<array{id: string, kind: string, text: string|null, sha256: string}> $photos
     */
    private function setPhotos(string $bottleId, array $photos): void
    {
        $existing = [];
        foreach ($this->db->table('bottle_photos')->where('bottle_id', $bottleId)->get()->getResultArray() as $row) {
            $existing[$row['id']] = $row;
        }
        foreach ($photos as $position => $photo) {
            $old    = $existing[$photo['id']] ?? null;
            $fields = ['kind' => $photo['kind'], 'text' => $photo['text'], 'position' => $position, 'sha256' => $photo['sha256']];
            if ($old === null) {
                $this->db->table('bottle_photos')->insert($fields + ['id' => $photo['id'], 'bottle_id' => $bottleId, 'created_at' => EditTime::serverNow()]);

                continue;
            }
            unset($existing[$photo['id']]);
            if ($old['sha256'] !== $photo['sha256']) {
                $fields['file_id'] = null;
                if ($old['file_id'] !== null) {
                    $this->deleteFileById((int) $old['file_id']);
                }
            }
            $this->db->table('bottle_photos')->where('id', $photo['id'])->update($fields);
        }
        foreach ($existing as $gone) {
            $this->db->table('bottle_photos')->where('id', $gone['id'])->delete();
            if ($gone['file_id'] !== null) {
                $this->deleteFileById((int) $gone['file_id']);
            }
        }
    }

    /**
     * A photo id of another bottle can't be taken over (it would move someone's photo).
     *
     * @throws Failure 409 id_taken
     */
    private function checkPhotoIds(string $bottleId, array $photos): void
    {
        $ids = array_column($photos, 'id');
        if ($ids !== [] && $this->db->table('bottle_photos')->whereIn('id', $ids)->where('bottle_id !=', $bottleId)->countAllResults() > 0) {
            throw new Failure(409, 'id_taken');
        }
    }

    /** `upload`: "label" and the photo ids whose file the server doesn't have yet. */
    private function missingFiles(string $bottleId): array
    {
        $row     = $this->db->table('bottles')->select('label_photo_sha256, label_photo_file_id')->where('id', $bottleId)->get()->getRowArray();
        $missing = ($row['label_photo_sha256'] !== null && $row['label_photo_file_id'] === null) ? [self::LABEL] : [];
        foreach ($this->db->table('bottle_photos')->select('id')->where('bottle_id', $bottleId)->where('file_id', null)
            ->orderBy('position')->get()->getResultArray() as $photo) {
            $missing[] = $photo['id'];
        }

        return $missing;
    }

    private function deleteFileById(int $fileNumber): void
    {
        $file = $this->db->table('files')->select('public_id')->where('id', $fileNumber)->get()->getRowArray();
        if ($file !== null) {
            (new FileStore())->delete($file['public_id']);
        }
    }

    /** `{url, urlExpiresAt}` for a stored file; both null while it isn't uploaded yet. */
    private static function link(FileStore $store, ?string $fileId): array
    {
        if ($fileId === null) {
            return ['url' => null, 'urlExpiresAt' => null];
        }
        $link = $store->signedUrl($fileId);

        return ['url' => $link['url'], 'urlExpiresAt' => $link['expiresAt']];
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function floatOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
