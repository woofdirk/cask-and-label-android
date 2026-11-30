<?php

namespace App\Libraries;

use Webweaver\Core\Libraries\Auth\Users;
use Webweaver\Core\Libraries\Sync\EditTime;

/**
 * `GET /account/export` (docs/spec/02-api.md §3): everything the server keeps about me, as one JSON file (GDPR right
 * of access). No password hashes, tokens or internal numbers; photos as signed links (valid 1 hour).
 */
final class AccountExport
{
    public function __construct(private readonly Visibility $v)
    {
    }

    public function build(): array
    {
        $db       = db_connect();
        $user     = $db->table('users')->where('id', $this->v->userId)->get()->getRowArray();
        $bottles  = new Bottles($this->v);
        $tastings = new Tastings($this->v);

        $memberships = $db->table('group_members m')->select('g.id, g.name, m.role, m.joined_at')
            ->join('groups g', 'g.id = m.group_id')->where('m.user_id', $this->v->userId)
            ->orderBy('m.joined_at')->get()->getResultArray();
        $onMyList = $db->table('bottle_holders h')->select('h.bottle_id, h.created_at, b.name')
            ->join('bottles b', 'b.id = h.bottle_id')->where('h.user_id', $this->v->userId)
            ->orderBy('h.created_at')->get()->getResultArray();
        $invites = $db->table('group_invites i')->select('i.code, i.group_id, i.created_at, i.expires_at, i.revoked_at')
            ->where('i.created_by', $this->v->userId)->orderBy('i.created_at')->get()->getResultArray();

        return [
            'exportedAt'  => EditTime::iso(EditTime::serverNow()),
            'account'     => (new Users())->json($user) + ['createdAt' => EditTime::iso($user['created_at'] . '.000'), 'language' => $user['locale']],
            'profile'     => (new Profiles($this->v->userId))->json(),
            'premium'     => (new PremiumRules($this->v->userId))->json(),
            'groups'      => array_map(static fn (array $m) => [
                'id' => $m['id'], 'name' => $m['name'], 'role' => $m['role'], 'joinedAt' => EditTime::iso($m['joined_at']),
            ], $memberships),
            'invitesMade' => array_map(static fn (array $i) => [
                'code' => $i['code'], 'groupId' => $i['group_id'], 'createdAt' => EditTime::iso($i['created_at']),
                'expiresAt' => EditTime::iso($i['expires_at']), 'revokedAt' => EditTime::iso($i['revoked_at']),
            ], $invites),
            'bottles'     => array_map($bottles->json(...), $db->table('bottles')->where('created_by', $this->v->userId)->orderBy('created_at')->get()->getResultArray()),
            'onMyList'    => array_map(static fn (array $h) => [
                'bottleId' => $h['bottle_id'], 'name' => $h['name'], 'since' => EditTime::iso($h['created_at']),
            ], $onMyList),
            'tastings'    => array_map($tastings->json(...), $db->table('tastings')->where('user_id', $this->v->userId)->orderBy('tasted_at')->get()->getResultArray()),
        ];
    }
}
