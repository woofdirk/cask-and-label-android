<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use Webweaver\Core\Libraries\Premium\DailyQuota;
use Webweaver\Core\Libraries\Premium\Premium;

/**
 * Free and Premium, checked on the server (docs/spec/01-rights.md §6, P-1 to P-4). Premium itself (subscriptions, the
 * trial month) is the core's; this adds Cask & Label's limits, as `CaskCore.Premium` on iOS.
 */
final class PremiumRules
{
    public const AI_SCAN = 'ai_scan';

    private readonly BaseConnection $db;

    public function __construct(private readonly int $userId)
    {
        $this->db = db_connect();
    }

    public function isPremium(): bool
    {
        return (new Premium())->isPremium($this->userId);
    }

    /**
     * My own groups (where I'm admin), oldest first.
     *
     * @return list<string>
     */
    public function ownGroups(): array
    {
        return array_column($this->db->table('group_members m')->select('g.id')
            ->join('groups g', 'g.id = m.group_id')
            ->where('m.user_id', $this->userId)->where('m.role', Visibility::ADMIN)
            ->orderBy('g.created_at')->orderBy('g.id')->get()->getResultArray(), 'id');
    }

    /** P-2: the group I chose (while I'm still its admin), otherwise my oldest own group; null without own groups. */
    public function freeGroupId(): ?string
    {
        $own    = $this->ownGroups();
        $chosen = $this->chosen()['free_group_id'] ?? null;

        return ($chosen !== null && in_array($chosen, $own, true)) ? $chosen : ($own[0] ?? null);
    }

    /** P-1: a new own group, unless that's more than the free number and I have no Premium. */
    public function canCreateGroup(): bool
    {
        return count($this->ownGroups()) < config('CaskAndLabel')->freeOwnGroups || $this->isPremium();
    }

    /** P-2: new invite codes with Premium, otherwise only in my free group. */
    public function canInvite(string $groupId): bool
    {
        return $this->freeGroupId() === $groupId || $this->isPremium();
    }

    /** P-3 in general: once, without Premium, with more than one own group. */
    public function canChooseFreeGroup(): bool
    {
        return ! $this->isPremium() && ($this->chosen()['free_group_chosen_at'] ?? null) === null && count($this->ownGroups()) > 1;
    }

    /**
     * P-3 for [groupId]: one of my own groups that isn't already the free one by default.
     *
     * @throws Failure 409 already_chosen, 403 not_allowed
     */
    public function chooseFreeGroup(string $groupId): void
    {
        if (($this->chosen()['free_group_chosen_at'] ?? null) !== null) {
            throw new Failure(409, 'already_chosen');
        }
        $own = $this->ownGroups();
        if (! $this->canChooseFreeGroup() || ! in_array($groupId, $own, true) || $own[0] === $groupId) {
            throw new Failure(403, 'not_allowed');
        }
        $this->db->table('profiles')->where('user_id', $this->userId)->where('free_group_chosen_at', null)
            ->update(['free_group_id' => $groupId, 'free_group_chosen_at' => \Webweaver\Core\Libraries\Sync\EditTime::serverNow()]);
    }

    /** The `premium` object of the answers (02-api.md §8): the core's status plus Cask & Label's fields. */
    public function json(): array
    {
        return (new Premium())->status($this->userId) + [
            'freeGroupId'        => $this->freeGroupId(),
            'canChooseFreeGroup' => $this->canChooseFreeGroup(),
            'aiScansLeftToday'   => (new DailyQuota(self::AI_SCAN, config('CaskAndLabel')->aiScansPerDay))->left($this->userId),
        ];
    }

    private function chosen(): ?array
    {
        return $this->db->table('profiles')->select('free_group_id, free_group_chosen_at')
            ->where('user_id', $this->userId)->get()->getRowArray();
    }
}
