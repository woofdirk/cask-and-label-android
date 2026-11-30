<?php

namespace App\Libraries\Erasers;

use Webweaver\Core\Libraries\Account\AccountDataEraser;
use Webweaver\Core\Libraries\Files\FileStore;

/**
 * Account deletion (A-ACC-1), after the tastings: the deleted account's own pending bottles that nobody tasted, with
 * their photos and holders. Bottles that others tasted stay, and their `created_by` is emptied when the account row
 * goes; so is `added_by` of holders it added for others (as on Supabase: the other person still holds the bottle). The account's files (also those of kept bottles: they're its
 * uploads) are removed by the core with the account.
 */
final class BottleEraser implements AccountDataEraser
{
    public function eraseBatch(int $userId, string $publicId, int $limit): int
    {
        $db  = db_connect();
        $ids = array_column($db->query(
            'SELECT b.id FROM bottles b WHERE b.created_by = ? AND b.status = ? AND NOT EXISTS (SELECT 1 FROM tastings t WHERE t.bottle_id = b.id) LIMIT ?',
            [$userId, 'pending', max(1, $limit)],
        )->getResultArray(), 'id');
        $store = new FileStore();
        foreach ($ids as $id) {
            $files = array_merge(
                array_column($db->table('bottles b')->select('f.public_id')->join('files f', 'f.id = b.label_photo_file_id')->where('b.id', $id)->get()->getResultArray(), 'public_id'),
                array_column($db->table('bottle_photos ph')->select('f.public_id')->join('files f', 'f.id = ph.file_id')->where('ph.bottle_id', $id)->get()->getResultArray(), 'public_id'),
            );
            $db->table('bottles')->where('id', $id)->delete();
            foreach ($files as $fileId) {
                $store->delete($fileId);
            }
        }

        return count($ids);
    }
}
