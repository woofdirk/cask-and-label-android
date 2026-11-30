<?php

namespace App\Libraries;

use CodeIgniter\Database\BaseConnection;
use Webweaver\Core\Libraries\Sync\EditTime;
use Webweaver\Core\Libraries\Uuid;

/**
 * Groups, members and invite codes for one account (docs/spec/01-rights.md §4–5, 02-api.md §4). Each action runs in
 * one transaction with its checks first, as the Supabase functions did; actions that change who is in a group lock
 * the group's row, so two of them on the same group run one after the other.
 *
 * A group I'm not a member of answers exactly like a missing one (`404 not_found`, principle 4).
 *
 * `groups` is a reserved word in MySQL 8: raw SQL quotes it (`` `groups` ``); the query builder does that itself.
 */
final class Groups
{
    /** A-INV-1: no I, O, 0 or 1, so a code is easy to read aloud and type. */
    public const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private readonly BaseConnection $db;

    public function __construct(private readonly Visibility $v)
    {
        $this->db = db_connect();
    }

    // ------------------------------------------------------------------ reads

    /** R-GRP-1: my groups, oldest first, as in `GET /groups`. */
    public function list(): array
    {
        $rows  = $this->v->groups()->orderBy('g.created_at')->orderBy('g.id')->get()->getResultArray();
        $rules = new PremiumRules($this->v->userId);
        $free  = $rules->freeGroupId();

        return array_map(fn (array $row) => $this->withEtag($this->json($row, $free)), $rows);
    }

    /** One of my groups as in the answers; `etag` is its snapshot's (left out inside the snapshot itself). */
    public function get(string $groupId, bool $withEtag = true): array
    {
        $json = $this->json($this->find($groupId), (new PremiumRules($this->v->userId))->freeGroupId());

        return $withEtag ? $this->withEtag($json) : $json;
    }

    private function withEtag(array $group): array
    {
        return $group + ['etag' => (new Snapshot($this->v))->etag($group['id'])];
    }

    /**
     * R-INV-1: the codes of a group of mine that still work (admins only).
     *
     * @throws Failure 404, 403 not_admin
     */
    public function invites(string $groupId): array
    {
        $this->findAsAdmin($groupId);
        $rows = $this->v->invites()->where('i.group_id', $groupId)->where('i.revoked_at', null)
            ->where('i.expires_at >', EditTime::serverNow())->orderBy('i.created_at')->get()->getResultArray();

        return array_map(self::inviteJson(...), $rows);
    }

    // ------------------------------------------------------------------ actions (§5)

    /**
     * A-GRP-1: a new group with me as its admin; P-1 (free: one own group).
     *
     * @throws Failure 403 premium_required
     */
    public function create(string $name): array
    {
        $now = EditTime::serverNow();
        $id  = Uuid::v4();
        $this->transaction(function () use ($name, $now, $id): void {
            // One create at a time per account, so two at once can't both pass P-1.
            $this->db->query('SELECT user_id FROM profiles WHERE user_id = ? FOR UPDATE', [$this->v->userId]);
            if (! (new PremiumRules($this->v->userId))->canCreateGroup()) {
                throw new Failure(403, 'premium_required');
            }
            $this->db->table('groups')->insert(['id' => $id, 'name' => $name, 'created_by' => $this->v->userId, 'created_at' => $now, 'updated_at' => $now]);
            $this->db->table('group_members')->insert(['group_id' => $id, 'user_id' => $this->v->userId, 'role' => Visibility::ADMIN, 'joined_at' => $now]);
        });

        return $this->get($id);
    }

    /**
     * A-INV-1: a new code; admins only, P-2 (free: only in the free group). The code comes from a cryptographic
     * random source (gap G-5) and is valid `inviteCodeDays` (G-6).
     *
     * @throws Failure 404, 403 not_admin, 403 premium_required
     */
    public function createInvite(string $groupId): array
    {
        $this->findAsAdmin($groupId);
        if (! (new PremiumRules($this->v->userId))->canInvite($groupId)) {
            throw new Failure(403, 'premium_required');
        }
        $now     = EditTime::serverNow();
        $expires = gmdate('Y-m-d H:i:s', time() + config('CaskAndLabel')->inviteCodeDays * 86400) . '.000';
        for ($attempt = 1; ; $attempt++) {
            $row = [
                'id' => Uuid::v4(), 'group_id' => $groupId, 'code' => self::newCode(), 'created_by' => $this->v->userId,
                'created_at' => $now, 'expires_at' => $expires,
            ];
            // A taken code (one in a billion per existing code) fails on the unique key: try another.
            if ($this->db->table('group_invites')->ignore(true)->insert($row) && $this->db->affectedRows() === 1) {
                return self::inviteJson($this->db->table('group_invites')->where('id', $row['id'])->get()->getRowArray());
            }
            if ($attempt >= 5) {
                throw new \RuntimeException('No free invite code after 5 tries.');
            }
        }
    }

    /**
     * A-INV-2: revoke a code of a group where I'm admin. A code that's already revoked stays revoked.
     *
     * @throws Failure 404 (also for an invite of another group), 403 not_admin
     */
    public function revokeInvite(string $groupId, string $inviteId): void
    {
        $this->findAsAdmin($groupId);
        $invite = $this->v->invites()->where('i.group_id', $groupId)->where('i.id', $inviteId)->get()->getRowArray();
        if ($invite === null) {
            throw Failure::notFound();
        }
        $this->db->table('group_invites')->where('id', $inviteId)->where('revoked_at', null)
            ->update(['revoked_at' => EditTime::serverNow()]);
    }

    /**
     * A-INV-3: join the group of a code. Case, spaces and dashes don't matter. Unknown, revoked and expired codes all
     * answer the same. Joining twice changes nothing; joining is always free.
     *
     * @throws Failure 404 invalid_code
     */
    public function accept(string $code): array
    {
        $code = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
        if (preg_match('/^[' . self::CODE_ALPHABET . ']{6}$/', $code) !== 1) {
            throw new Failure(404, 'invalid_code');
        }
        $groupId = null;
        $this->transaction(function () use ($code, &$groupId): void {
            $invite = $this->db->table('group_invites')->where('code', $code)->where('revoked_at', null)
                ->where('expires_at >', EditTime::serverNow())->get()->getRowArray();
            if ($invite === null) {
                throw new Failure(404, 'invalid_code');
            }
            $groupId = $invite['group_id'];
            $this->lockGroup($groupId);
            if ($this->v->isMember($groupId)) {
                return;
            }
            $now = EditTime::serverNow();
            $this->db->table('group_members')->insert(['group_id' => $groupId, 'user_id' => $this->v->userId, 'role' => Visibility::MEMBER, 'joined_at' => $now]);
            $this->touch($groupId, $now);
        });

        return $this->get($groupId);
    }

    /**
     * A-GRP-5: leave a group. My tastings in it become private ([keepAsPrivate]) or are deleted, with delete markers
     * so my other devices follow. Then A-GRP-6.
     *
     * @throws Failure 404
     */
    public function leave(string $groupId, bool $keepAsPrivate): void
    {
        $this->find($groupId);
        if (! $keepAsPrivate) {
            // Each delete is final on its own (and leaves its marker); leaving after a failure halfway finds the rest.
            $ids = array_column($this->db->table('tastings')->select('id')->where('group_id', $groupId)
                ->where('user_id', $this->v->userId)->get()->getResultArray(), 'id');
            $tastingsOfMine = new Tastings($this->v);
            foreach ($ids as $id) {
                $tastingsOfMine->delete($id);
            }
        }
        self::endMembership($groupId, $this->v->userId);
    }

    /**
     * A-EVE-1: start the tasting evening for the group (members). It counts as running for 12 hours.
     *
     * @throws Failure 404
     */
    public function startEvening(string $groupId): array
    {
        $this->find($groupId);
        $now = EditTime::serverNow();
        $this->db->table('groups')->where('id', $groupId)
            ->update(['tasting_started_at' => $now, 'tasting_ended_at' => null, 'updated_at' => $now]);

        return $this->get($groupId);
    }

    /**
     * A-EVE-2: stop it (members), only if one was started.
     *
     * @throws Failure 404
     */
    public function stopEvening(string $groupId): array
    {
        $this->find($groupId);
        $now = EditTime::serverNow();
        $this->db->table('groups')->where('id', $groupId)->where('tasting_started_at IS NOT NULL', null, false)
            ->update(['tasting_ended_at' => $now, 'updated_at' => $now]);

        return $this->get($groupId);
    }

    /**
     * Ends one membership: leaving (A-GRP-5), account deletion (A-ACC-1), later an admin removing someone (R-MEM-4).
     * The member's tastings still in the group become private (G-7). Then A-GRP-6: nobody left → the group goes (its
     * invites with it); members left but no admin → whoever joined first becomes admin (ties: lowest account number).
     * Returns false when [userId] wasn't a member.
     */
    public static function endMembership(string $groupId, int $userId): bool
    {
        $db    = db_connect();
        $ended = false;
        Transaction::run(static function () use ($db, $groupId, $userId, &$ended): void {
            if ($db->query('SELECT id FROM `groups` WHERE id = ? FOR UPDATE', [$groupId])->getRowArray() === null) {
                return;
            }
            $now = EditTime::serverNow();
            $db->table('tastings')->where('group_id', $groupId)->where('user_id', $userId)
                ->update(['group_id' => null, 'updated_at' => $now]);
            $db->table('group_members')->where('group_id', $groupId)->where('user_id', $userId)->delete();
            $ended = $db->affectedRows() > 0;

            $left = $db->table('group_members')->where('group_id', $groupId)->countAllResults();
            if ($left === 0) {
                $db->table('groups')->where('id', $groupId)->delete();

                return;
            }
            if ($db->table('group_members')->where('group_id', $groupId)->where('role', Visibility::ADMIN)->countAllResults() === 0) {
                $first = $db->table('group_members')->select('user_id')->where('group_id', $groupId)
                    ->orderBy('joined_at')->orderBy('user_id')->limit(1)->get()->getRowArray();
                $db->table('group_members')->where('group_id', $groupId)->where('user_id', $first['user_id'])
                    ->update(['role' => Visibility::ADMIN]);
            }
            $db->table('groups')->where('id', $groupId)->update(['updated_at' => $now]);
        });

        return $ended;
    }

    // ------------------------------------------------------------------ helpers

    /** @throws Failure 404 when I'm not a member (or it doesn't exist, or the id isn't a UUID) */
    private function find(string $groupId): array
    {
        $row = Uuid::isValid($groupId) ? $this->v->groups()->where('g.id', $groupId)->get()->getRowArray() : null;
        if ($row === null) {
            throw Failure::notFound();
        }

        return $row;
    }

    /** @throws Failure 404, 403 not_admin */
    private function findAsAdmin(string $groupId): array
    {
        $row = $this->find($groupId);
        if (! $this->v->isAdmin($groupId)) {
            throw new Failure(403, 'not_admin');
        }

        return $row;
    }

    private function json(array $group, ?string $freeGroupId): array
    {
        $members = $this->v->members()
            ->select('u.public_id, p.display_name, m.role, m.joined_at, m.user_id')
            ->join('users u', 'u.id = m.user_id')
            ->join('profiles p', 'p.user_id = m.user_id', 'left')
            ->where('m.group_id', $group['id'])->orderBy('m.joined_at')->orderBy('m.user_id')
            ->get()->getResultArray();
        $myRole = null;
        foreach ($members as $member) {
            if ((int) $member['user_id'] === $this->v->userId) {
                $myRole = $member['role'];
            }
        }

        return [
            'id'               => $group['id'],
            'name'             => $group['name'],
            'createdAt'        => EditTime::iso($group['created_at']),
            'myRole'           => $myRole,
            'members'          => array_map(static fn (array $m) => [
                'userId'      => $m['public_id'],
                'displayName' => $m['display_name'],
                'role'        => $m['role'],
                'joinedAt'    => EditTime::iso($m['joined_at']),
            ], $members),
            'tastingStartedAt' => EditTime::iso($group['tasting_started_at']),
            'tastingEndedAt'   => EditTime::iso($group['tasting_ended_at']),
            // P-2, for the app's "Nodig uit": only ever true for one of my own groups.
            'isFreeGroup'      => $myRole === Visibility::ADMIN && $freeGroupId === $group['id'],
        ];
    }

    private static function inviteJson(array $row): array
    {
        return [
            'id'        => $row['id'],
            'code'      => $row['code'],
            'createdAt' => EditTime::iso($row['created_at']),
            'expiresAt' => EditTime::iso($row['expires_at']),
        ];
    }

    private static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < 6; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }

        return $code;
    }

    private function lockGroup(string $groupId): void
    {
        $this->db->query('SELECT id FROM `groups` WHERE id = ? FOR UPDATE', [$groupId]);
    }

    private function touch(string $groupId, string $now): void
    {
        $this->db->table('groups')->where('id', $groupId)->update(['updated_at' => $now]);
    }

    private function transaction(callable $work): void
    {
        Transaction::run($work);
    }
}
