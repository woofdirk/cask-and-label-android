<?php

namespace App\Libraries\Erasers;

use App\Libraries\Bottles;
use Webweaver\Core\Libraries\Account\AccountDataEraser;

/**
 * Account deletion (A-ACC-1), first step: the deleted account's tastings. No delete markers: the account goes too.
 * A bottle of an earlier deleted account that was kept only for these tastings goes with them.
 */
final class TastingEraser implements AccountDataEraser
{
    public function eraseBatch(int $userId, string $publicId, int $limit): int
    {
        $db   = db_connect();
        $rows = $db->table('tastings')->select('id, bottle_id')->where('user_id', $userId)->limit(max(1, $limit))->get()->getResultArray();
        if ($rows !== []) {
            $db->table('tastings')->whereIn('id', array_column($rows, 'id'))->delete();
        }
        // Bottles of deleted accounts that only these tastings kept alive go now (with their photos).
        foreach (array_unique(array_column($rows, 'bottle_id')) as $bottleId) {
            Bottles::removeIfOrphaned($bottleId);
        }

        return count($rows);
    }
}
