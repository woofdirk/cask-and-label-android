<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;

/**
 * The visibility layer (docs/spec/01-rights.md §1 principle 3, §3–4): who may read and change which rows, for one
 * account. Every read and write of the app's tables goes through here; controllers never write their own `WHERE`
 * for these tables.
 *
 * Each read rule is one SQL condition. Lists use it as a scoped query (`bottles()`, `tastings()`, …) and single
 * checks run the same query for one id (`canReadBottle()`), so a list and a single read can never disagree.
 *
 * Accounts are `users.id` numbers here; only server-made integers go into SQL. Ids from requests are always bound.
 * A row that may not be read must answer exactly like a missing row (`404`, principle 4): callers use the scoped
 * queries to find rows, never the bare table.
 */
final class Visibility
{
    public const ADMIN  = 'admin';
    public const MEMBER = 'member';

    private readonly BaseConnection $db;
    private ?bool $catalogAdmin = null;

    public function __construct(public readonly int $userId)
    {
        $this->db = db_connect();
    }

    /** For the signed-in caller of this request (after the `bearerAuth` filter). */
    public static function forCurrentUser(): self
    {
        $id = service('currentUser')->id();
        if ($id === null) {
            throw new \LogicException('Visibility needs a signed-in caller (bearerAuth filter).');
        }

        return new self($id);
    }

    // ------------------------------------------------------------------ helpers (§3)

    /** `isMember(G)`: I'm a member of G (any role). */
    public function isMember(string $groupId): bool
    {
        return $this->role($groupId) !== null;
    }

    /** `isAdmin(G)`: I'm admin of G. */
    public function isAdmin(string $groupId): bool
    {
        return $this->role($groupId) === self::ADMIN;
    }

    /** My role in G, or null when I'm not a member. */
    public function role(string $groupId): ?string
    {
        $row = $this->db->table('group_members')->select('role')
            ->where('group_id', $groupId)->where('user_id', $this->userId)
            ->get()->getRowArray();

        return $row['role'] ?? null;
    }

    /** `sharesGroupWith(U)`: I share at least one group with U. Not true for myself without a group. */
    public function sharesGroupWith(int $userId): bool
    {
        return $this->db->table('group_members mine')
            ->join('group_members theirs', 'theirs.group_id = mine.group_id')
            ->where('mine.user_id', $this->userId)->where('theirs.user_id', $userId)
            ->countAllResults() > 0;
    }

    /** `isCatalogAdmin()`: listed in `catalog_admins`, which is set only directly in the database (R-CAD-1). */
    public function isCatalogAdmin(): bool
    {
        return $this->catalogAdmin ??= $this->db->table('catalog_admins')->where('user_id', $this->userId)->countAllResults() > 0;
    }

    /** `canReadBottle(B)`: R-BOT-1. */
    public function canReadBottle(string $bottleId): bool
    {
        return $this->bottles()->where('b.id', $bottleId)->countAllResults() > 0;
    }

    // ------------------------------------------------------------------ scoped reads (§4)

    /** R-PRO-1: my profile, and those of my co-members. Alias `p`. */
    public function profiles(): BaseBuilder
    {
        return $this->db->table('profiles p')
            ->where('(p.user_id = ' . $this->userId . ' OR p.user_id IN (' . $this->coMembersSql() . '))', null, false);
    }

    /** R-GRP-1: groups I'm a member of. Alias `g`. */
    public function groups(): BaseBuilder
    {
        return $this->db->table('groups g')->where('g.id IN (' . $this->myGroupsSql() . ')', null, false);
    }

    /** R-MEM-1: memberships of the groups I'm in. Alias `m`. */
    public function members(): BaseBuilder
    {
        return $this->db->table('group_members m')->where('m.group_id IN (' . $this->myGroupsSql() . ')', null, false);
    }

    /** R-INV-1: invites of the groups where I'm admin. Alias `i`. */
    public function invites(): BaseBuilder
    {
        return $this->db->table('group_invites i')->where('i.group_id IN (' . $this->myGroupsSql(self::ADMIN) . ')', null, false);
    }

    /** R-BOT-1: bottles I may read. Alias `b`. */
    public function bottles(): BaseBuilder
    {
        return $this->db->table('bottles b')->where($this->readableBottleSql('b'), null, false);
    }

    /** R-PHO-1: photos of bottles I may read. Alias `ph`. */
    public function bottlePhotos(): BaseBuilder
    {
        return $this->db->table('bottle_photos ph')->where('ph.bottle_id IN (' . $this->readableBottleIdsSql() . ')', null, false);
    }

    /** R-HOL-1: for bottles I may read, holders that are me, that I added, or that are co-members of mine. Alias `h`. */
    public function holders(): BaseBuilder
    {
        return $this->db->table('bottle_holders h')
            ->where('h.bottle_id IN (' . $this->readableBottleIdsSql() . ')', null, false)
            ->where('(h.user_id = ' . $this->userId . ' OR h.added_by = ' . $this->userId
                . ' OR h.user_id IN (' . $this->coMembersSql() . '))', null, false);
    }

    /** R-TAS-1: my tastings, and those shared with a group I'm in. Alias `t`. */
    public function tastings(): BaseBuilder
    {
        return $this->db->table('tastings t')->where($this->readableTastingSql('t'), null, false);
    }

    // ------------------------------------------------------------------ write rules (§4)

    /**
     * R-BOT-3, R-PHO-2, R-FIL-2: the creator changes a bottle, its photos and their files while it's `pending`.
     *
     * @param array{created_by: int|string|null, status: string} $bottle a row read through `bottles()`
     */
    public function canChangeBottle(array $bottle): bool
    {
        return $this->isMine($bottle['created_by']) && $bottle['status'] === 'pending';
    }

    /**
     * R-BOT-5: as R-BOT-3, and no tasting by anyone else is left (the caller deletes my own tastings of it first).
     *
     * @param array{id: string, created_by: int|string|null, status: string} $bottle
     */
    public function canDeleteBottle(array $bottle): bool
    {
        return $this->canChangeBottle($bottle)
            && $this->db->table('tastings')->where('bottle_id', $bottle['id'])->where('user_id !=', $this->userId)->countAllResults() === 0;
    }

    /** R-HOL-2: I may read the bottle, and the holder is me or a co-member of mine. */
    public function canAddHolder(string $bottleId, int $holderUserId): bool
    {
        return $this->canReadBottle($bottleId)
            && ($holderUserId === $this->userId || $this->sharesGroupWith($holderUserId));
    }

    /**
     * R-HOL-3: whoever added it, or the holder.
     *
     * @param array{user_id: int|string, added_by: int|string|null} $holder
     */
    public function canRemoveHolder(array $holder): bool
    {
        return $this->isMine($holder['user_id']) || $this->isMine($holder['added_by']);
    }

    /**
     * R-TAS-2, R-TAS-3 and gap G-3: may a tasting of mine sit in [groupId] (null = private) for [bottleId]? Null when
     * allowed, otherwise the error code of 02-api.md §6: `not_a_member` or `bottle_unknown`.
     */
    public function tastingPlacementError(?string $groupId, string $bottleId): ?string
    {
        if ($groupId !== null && ! $this->isMember($groupId)) {
            return 'not_a_member';
        }
        if (! $this->canReadBottle($bottleId)) {
            return 'bottle_unknown';
        }

        return null;
    }

    /**
     * R-TAS-3, R-TAS-4: only my own tastings.
     *
     * @param array{user_id: int|string} $tasting
     */
    public function canChangeTasting(array $tasting): bool
    {
        return $this->isMine($tasting['user_id']);
    }

    // ------------------------------------------------------------------ SQL fragments

    /** R-BOT-1 (a)–(e) for the bottle row with alias [b]. */
    private function readableBottleSql(string $b): string
    {
        if ($this->isCatalogAdmin()) {
            return '1 = 1';                                                                  // (c)
        }
        $me = $this->userId;

        return "({$b}.status = 'approved'"                                                   // (a)
            . " OR {$b}.created_by = {$me}"                                                  // (b)
            . " OR {$b}.id IN (SELECT tg.bottle_id FROM tastings tg WHERE tg.group_id IN (" . $this->myGroupsSql() . '))' // (d)
            . " OR ({$b}.visibility = 'groups' AND {$b}.created_by IN (" . $this->coMembersSql() . ')))';               // (e)
    }

    private function readableBottleIdsSql(): string
    {
        return 'SELECT rb.id FROM bottles rb WHERE ' . $this->readableBottleSql('rb');
    }

    /** R-TAS-1 for the tasting row with alias [t]. */
    private function readableTastingSql(string $t): string
    {
        return "({$t}.user_id = {$this->userId} OR {$t}.group_id IN (" . $this->myGroupsSql() . '))';
    }

    /** The ids of my groups, or only those where I have [role]. */
    private function myGroupsSql(?string $role = null): string
    {
        $sql = 'SELECT mg.group_id FROM group_members mg WHERE mg.user_id = ' . $this->userId;

        return $role === null ? $sql : $sql . ' AND mg.role = ' . $this->db->escape($role);
    }

    /** Everyone who shares a group with me (myself included when I'm in a group). */
    private function coMembersSql(): string
    {
        return 'SELECT cm.user_id FROM group_members cm WHERE cm.group_id IN (' . $this->myGroupsSql() . ')';
    }

    private function isMine(int|string|null $userId): bool
    {
        return $userId !== null && (int) $userId === $this->userId;
    }
}
