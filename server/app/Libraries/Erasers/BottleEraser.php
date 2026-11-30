<?php

namespace App\Libraries\Erasers;

use App\Libraries\Bottles;
use Webweaver\Core\Libraries\Account\AccountDataEraser;
use Webweaver\Core\Libraries\Files\FileStore;

/**
 * Account deletion (A-ACC-1), after the tastings: the deleted account's own bottles.
 *
 * - Nobody else uses it (a pending bottle without tastings, and on nobody else's list): it goes with its photos.
 * - Shared (someone else tasted it or has it on their list), or in the catalog: it stays for them, with its photos.
 *   Their files are released, so the core doesn't delete them with the account; `created_by` is emptied when the
 *   account row goes. Once nobody uses it any more, `Bottles::removeIfOrphaned` removes it and its photos.
 */
final class BottleEraser implements AccountDataEraser
{
    public function eraseBatch(int $userId, string $publicId, int $limit): int
    {
        $db    = db_connect();
        $limit = max(1, $limit);
        $ids   = array_column($db->query(
            'SELECT b.id FROM bottles b WHERE b.created_by = ? AND b.status = ?
               AND NOT EXISTS (SELECT 1 FROM tastings t WHERE t.bottle_id = b.id)
               AND NOT EXISTS (SELECT 1 FROM bottle_holders h WHERE h.bottle_id = b.id AND h.user_id <> ?)
             LIMIT ?',
            [$userId, 'pending', $userId, $limit],
        )->getResultArray(), 'id');
        $store = new FileStore();
        foreach ($ids as $id) {
            $files = Bottles::filesOf($id);
            $db->table('bottles')->where('id', $id)->delete();
            foreach ($files as $fileId) {
                $store->delete($fileId);
            }
        }
        if ($ids !== []) {
            return count($ids);
        }

        // What's left of this account's bottles stays for others: keep their files.
        $kept = array_column($db->query(
            'SELECT f.public_id FROM files f
               JOIN bottles b ON b.created_by = ? AND f.id = b.label_photo_file_id
              WHERE f.user_id = ?
             UNION
             SELECT f.public_id FROM files f
               JOIN bottle_photos ph ON ph.file_id = f.id
               JOIN bottles b ON b.id = ph.bottle_id AND b.created_by = ?
              WHERE f.user_id = ?
             LIMIT ?',
            [$userId, $userId, $userId, $userId, $limit],
        )->getResultArray(), 'public_id');
        foreach ($kept as $fileId) {
            $store->release($fileId);
        }

        return count($kept);
    }
}
