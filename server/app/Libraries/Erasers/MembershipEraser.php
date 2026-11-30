<?php

namespace App\Libraries\Erasers;

use App\Libraries\Groups;
use Webweaver\Core\Libraries\Account\AccountDataEraser;

/**
 * Account deletion (A-ACC-1): the memberships of the deleted account, one group at a time, each with A-GRP-6 (an
 * empty group goes, a group without admin gets one). Runs after the tastings and bottles erasers; the profile and
 * holders go with the account row (foreign keys).
 */
final class MembershipEraser implements AccountDataEraser
{
    public function eraseBatch(int $userId, string $publicId, int $limit): int
    {
        $groups = array_column(db_connect()->table('group_members')->select('group_id')->where('user_id', $userId)
            ->limit(max(1, min($limit, 100)))->get()->getResultArray(), 'group_id');
        foreach ($groups as $groupId) {
            Groups::endMembership($groupId, $userId);
        }

        return count($groups);
    }
}
