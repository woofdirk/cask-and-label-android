<?php

namespace App\Libraries;

use Webweaver\Core\Libraries\Sync\EditTime;

/** My profile (docs/spec/01-rights.md R-PRO-2, R-PRO-3; 02-api.md §3). Others' profiles come only inside groups. */
final class Profiles
{
    public function __construct(private readonly int $userId)
    {
    }

    /** `{displayName, adultConfirmedAt}`, or null until it's made. */
    public function json(): ?array
    {
        $row = db_connect()->table('profiles')->where('user_id', $this->userId)->get()->getRowArray();

        return $row === null ? null : [
            'displayName'      => $row['display_name'],
            'adultConfirmedAt' => EditTime::iso($row['adult_confirmed_at']),
        ];
    }

    /**
     * Creates or changes my profile. [adultConfirmedAt] (stored form) is needed to create it and kept from then on:
     * it's the 18+ check of the first start.
     *
     * @throws Failure 422 invalid_field (no adultConfirmedAt on the first call)
     */
    public function put(string $displayName, ?string $adultConfirmedAt): array
    {
        $db  = db_connect();
        $now = EditTime::serverNow();
        if ($db->table('profiles')->where('user_id', $this->userId)->countAllResults() > 0) {
            $db->table('profiles')->where('user_id', $this->userId)->update(['display_name' => $displayName, 'updated_at' => $now]);
        } else {
            if ($adultConfirmedAt === null) {
                throw new Failure(422, 'invalid_field');
            }
            // A second first call at the same moment only changes the name.
            $db->query(
                'INSERT INTO profiles (user_id, display_name, adult_confirmed_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), updated_at = VALUES(updated_at)',
                [$this->userId, $displayName, $adultConfirmedAt, $now, $now],
            );
        }

        return $this->json();
    }
}
