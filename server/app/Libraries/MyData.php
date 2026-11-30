<?php

namespace App\Libraries;

use Webweaver\Core\Libraries\Sync\ChangeFeed;
use Webweaver\Core\Libraries\Sync\SyncTable;

/**
 * My own data down (docs/spec/03-sync.md §6): the restore (`GET /me/data`) and what changed on my other devices
 * (`GET /me/changes`). Both hand out only my own rows, plus for the restore the bottles of others on my list.
 */
final class MyData
{
    private const KINDS = ['own', 'held', 'tasting'];

    public function __construct(private readonly Visibility $v)
    {
    }

    /**
     * One page of the restore: my bottles, then others' bottles on my list (that I may still read), then my tastings,
     * each by id. Null for a cursor that can't be read.
     *
     * @return array{items: list<array>, nextCursor: string|null}|null
     */
    public function restorePage(?string $cursor, int $limit): ?array
    {
        [$kind, $after] = ['own', ''];
        if ($cursor !== null && $cursor !== '') {
            $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
            if ($raw === false || preg_match('/^(own|held|tasting)\|([0-9a-f-]{36})?$/', $raw, $m) !== 1) {
                return null;
            }
            [$kind, $after] = [$m[1], $m[2] ?? ''];
        }
        $bottles  = new Bottles($this->v);
        $tastings = new Tastings($this->v);
        $items    = [];
        for ($k = array_search($kind, self::KINDS, true); $k < count(self::KINDS); $k++, $after = '') {
            $kind  = self::KINDS[$k];
            $query = match ($kind) {
                'own'     => $this->v->bottles()->select('b.*, b.id AS sort_id')->where('b.created_by', $this->v->userId),
                'held'    => $this->v->bottles()->select('b.*, b.id AS sort_id')
                    ->join('bottle_holders mh', 'mh.bottle_id = b.id AND mh.user_id = ' . $this->v->userId)
                    ->groupStart()->where('b.created_by IS NULL', null, false)->orWhere('b.created_by !=', $this->v->userId)->groupEnd(),
                'tasting' => $this->v->tastings()->select('t.*, t.id AS sort_id')->where('t.user_id', $this->v->userId),
            };
            $alias = $kind === 'tasting' ? 't' : 'b';
            if ($after !== '') {
                $query->where($alias . '.id >', $after);
            }
            $rows = $query->orderBy($alias . '.id')->limit($limit - count($items) + 1)->get()->getResultArray();
            foreach ($rows as $row) {
                if (count($items) === $limit) {
                    // Continue after the last item handed out, which may be of the kind before this one.
                    return ['items' => $items, 'nextCursor' => self::cursor($last[0], $last[1])];
                }
                $items[] = ['type' => $kind === 'tasting' ? 'tasting' : 'bottle']
                    + ($kind === 'tasting' ? $tastings->json($row) : $bottles->json($row));
                $last = [$kind, $row['sort_id']];
            }
        }

        return ['items' => $items, 'nextCursor' => null];
    }

    /**
     * `GET /me/changes`: my own bottles and tastings stored after [since], and my delete markers. Null when the
     * cursor is too old or unreadable (`410 reset_required`: the phone restores instead).
     *
     * @return array{items: list<array>, cursor: string, more: bool}|null
     */
    public function changes(?string $since, int $limit = 500): ?array
    {
        $bottles  = new Bottles($this->v);
        $tastings = new Tastings($this->v);

        return (new ChangeFeed())
            ->source(new SyncTable('bottles', 'bottle', 'created_by'), $bottles->json(...))
            ->source(new SyncTable('tastings', 'tasting'), $tastings->json(...))
            ->since($this->v->userId, $since, $limit);
    }

    private static function cursor(string $kind, string $lastId): string
    {
        return rtrim(strtr(base64_encode($kind . '|' . $lastId), '+/', '-_'), '=');
    }
}
