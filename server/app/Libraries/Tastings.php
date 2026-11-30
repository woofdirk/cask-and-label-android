<?php

namespace App\Libraries;

use Webweaver\Core\Libraries\Sync\EditTime;
use Webweaver\Core\Libraries\Sync\SyncTable;

/**
 * Tastings ("scores") for one account (docs/spec/01-rights.md R-TAS; 02-api.md §6; 03-sync.md §3–4). Only my own are
 * written; where one may sit (my group or private, a bottle I may read) is the visibility layer's rule.
 */
final class Tastings
{
    private readonly SyncTable $table;

    public function __construct(private readonly Visibility $v)
    {
        $this->table = new SyncTable('tastings', 'tasting');
    }

    /**
     * `PUT /tastings/{id}` with checked columns (Input::tasting).
     *
     * @return array{status: int, body: array}
     *
     * @throws Failure 403 not_a_member, 422 bottle_unknown, 409 id_taken, 410 gone
     */
    public function put(string $id, string $editedAt, array $fields): array
    {
        $error = $this->v->tastingPlacementError($fields['group_id'], $fields['bottle_id']);
        if ($error !== null) {
            throw new Failure($error === 'not_a_member' ? 403 : 422, $error);
        }
        $result = $this->table->put($id, $this->v->userId, $editedAt, $fields);

        return match ($result['result']) {
            SyncTable::GONE     => throw new Failure(410, 'gone'),
            SyncTable::ID_TAKEN => throw new Failure(409, 'id_taken'),
            SyncTable::STALE    => ['status' => 200, 'body' => ['tasting' => $this->json($result['row']), 'stale' => true]],
            SyncTable::CREATED  => ['status' => 201, 'body' => ['tasting' => $this->json($result['row'])]],
            default             => ['status' => 200, 'body' => ['tasting' => $this->json($result['row'])]],
        };
    }

    /** `DELETE /tastings/{id}`: only my own (R-TAS-4); missing, deleted before or someone else's all end the same. */
    public function delete(string $id): void
    {
        $bottleId = null;
        $result   = $this->table->delete($id, $this->v->userId, static function (array $row) use (&$bottleId): void {
            $bottleId = $row['bottle_id'];
        });
        if ($result === SyncTable::DELETED) {
            Bottles::removeIfOrphaned($bottleId);
        }
    }

    /** The tasting as in the answers. */
    public function json(array $row): array
    {
        $user = db_connect()->table('users')->select('public_id')->where('id', $row['user_id'])->get()->getRowArray();

        return [
            'id'             => $row['id'],
            'bottleId'       => $row['bottle_id'],
            'userId'         => $user['public_id'] ?? null,
            'groupId'        => $row['group_id'],
            'scoreHalfSteps' => (int) $row['score_half_steps'],
            'nose'           => $row['nose'],
            'palate'         => $row['palate'],
            'finish'         => $row['finish'],
            'flavorWords'    => json_decode($row['flavor_words'], true),
            'pricePaidEur'   => $row['price_paid_eur'] === null ? null : (float) $row['price_paid_eur'],
            'tastedAt'       => EditTime::iso($row['tasted_at']),
            'createdAt'      => EditTime::iso($row['created_at']),
            'updatedAt'      => EditTime::iso($row['updated_at']),
            'editedAt'       => EditTime::iso($row['edited_at']),
        ];
    }
}
