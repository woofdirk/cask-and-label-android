<?php

namespace App\Libraries;

use Webweaver\Core\Libraries\Sync\Etag;

/**
 * Everything of one group that I may read, as one piece the phone replaces its copy with (docs/spec/03-sync.md §5):
 * the group, the tastings shared with it (with taster and bottle name) and the bottles readable through it: tasted in
 * it (R-BOT-1 d) or shared by a member with their groups (e), each with the holders I may see and photo links.
 *
 * The ETag leaves out the signed links (they change every second), so an unchanged group answers `304`.
 */
final class Snapshot
{
    public function __construct(private readonly Visibility $v)
    {
    }

    /** @throws Failure 404 when I'm not a member */
    public function build(string $groupId): array
    {
        $group    = (new Groups($this->v))->get($groupId, withEtag: false);
        $tastings = new Tastings($this->v);
        $bottles  = new Bottles($this->v);

        $tastingRows = $this->v->tastings()->select('t.*, p.display_name, b.name AS bottle_name, b.age_years AS bottle_age')
            ->join('profiles p', 'p.user_id = t.user_id', 'left')
            ->join('bottles b', 'b.id = t.bottle_id')
            ->where('t.group_id', $groupId)->orderBy('t.tasted_at')->orderBy('t.id')->get()->getResultArray();

        $bottleRows = $this->v->bottles()->select('b.*')
            ->groupStart()
                ->where('b.id IN (SELECT st.bottle_id FROM tastings st WHERE st.group_id = ' . db_connect()->escape($groupId) . ')', null, false)
                ->orGroupStart()
                    ->where('b.visibility', 'groups')
                    ->where('b.created_by IN (SELECT sm.user_id FROM group_members sm WHERE sm.group_id = ' . db_connect()->escape($groupId) . ')', null, false)
                ->groupEnd()
            ->groupEnd()
            ->orderBy('b.name')->orderBy('b.id')->get()->getResultArray();

        return [
            'group'    => $group,
            'tastings' => array_map(static fn (array $t) => $tastings->json($t) + [
                'displayName' => $t['display_name'],
                'bottle'      => ['id' => $t['bottle_id'], 'name' => $t['bottle_name'], 'ageYears' => $t['bottle_age'] === null ? null : (int) $t['bottle_age']],
            ], $tastingRows),
            'bottles'  => array_map($bottles->json(...), $bottleRows),
        ];
    }

    /** The ETag of a group's snapshot, as in `GET /groups` (`etag`) and on the snapshot itself. */
    public function etag(string $groupId): string
    {
        return self::etagOf($this->build($groupId));
    }

    /** Over the content, without the signed links and their expiry. */
    public static function etagOf(array $snapshot): string
    {
        return Etag::of(self::withoutLinks($snapshot));
    }

    private static function withoutLinks(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        unset($value['url'], $value['urlExpiresAt']);

        return array_map(self::withoutLinks(...), $value);
    }
}
