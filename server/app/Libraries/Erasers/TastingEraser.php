<?php

namespace App\Libraries\Erasers;

use Webweaver\Core\Libraries\Account\AccountDataEraser;

/** Account deletion (A-ACC-1), first step: the deleted account's tastings. No delete markers: the account goes too. */
final class TastingEraser implements AccountDataEraser
{
    public function eraseBatch(int $userId, string $publicId, int $limit): int
    {
        $db  = db_connect();
        $ids = array_column($db->table('tastings')->select('id')->where('user_id', $userId)->limit(max(1, $limit))->get()->getResultArray(), 'id');
        if ($ids !== []) {
            $db->table('tastings')->whereIn('id', $ids)->delete();
        }

        return count($ids);
    }
}
