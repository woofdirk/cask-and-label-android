<?php

namespace App\Libraries\Erasers;

use App\Libraries\Bottles;
use Webweaver\Core\Libraries\Account\AccountDataEraser;

/**
 * Account deletion (A-ACC-1), after the bottles: the deleted account's own list ("Fles van": rows where it's the
 * holder). A bottle of an earlier deleted account that only this list kept alive goes with it. Holders this account
 * added for others stay (their `added_by` is emptied with the account row).
 */
final class HolderEraser implements AccountDataEraser
{
    public function eraseBatch(int $userId, string $publicId, int $limit): int
    {
        $db      = db_connect();
        $bottles = array_column($db->table('bottle_holders')->select('bottle_id')->where('user_id', $userId)
            ->limit(max(1, $limit))->get()->getResultArray(), 'bottle_id');
        if ($bottles === []) {
            return 0;
        }
        $db->table('bottle_holders')->where('user_id', $userId)->whereIn('bottle_id', $bottles)->delete();
        foreach ($bottles as $bottleId) {
            Bottles::removeIfOrphaned($bottleId);
        }

        return count($bottles);
    }
}
