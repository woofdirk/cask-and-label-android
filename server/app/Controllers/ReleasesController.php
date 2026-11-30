<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Sync\EditTime;

/** `GET /releases/{platform}`: the update check, public (docs/spec/01-rights.md R-REL-1, 02-api.md §9). */
class ReleasesController extends AppController
{
    public function show(string $platform): ResponseInterface
    {
        $row = in_array($platform, ['ios', 'android'], true)
            ? db_connect()->table('app_releases')->where('platform', $platform)->get()->getRowArray()
            : null;
        if ($row === null) {
            return $this->fail(404, 'not_found');
        }

        return $this->json([
            'latestBuild'   => (int) $row['latest_build'],
            'latestVersion' => $row['latest_version'],
            'minimumBuild'  => (int) $row['minimum_build'],
            'message'       => $row['message'],
            'updateUrl'     => $row['update_url'],
            'updatedAt'     => EditTime::iso($row['updated_at'] . '.000'),
        ]);
    }
}
