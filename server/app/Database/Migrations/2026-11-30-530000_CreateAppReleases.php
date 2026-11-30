<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * The update check: newest and minimum build per platform (`GET /v1/releases/{platform}`, R-REL-1). Written only
 * directly in the database or by the deploy script (R-REL-2), never through the API. From Supabase
 * `20261107300000_app_releases`. No rows here: the move from Supabase brings iOS's row, Android's is added at its
 * first release on this server.
 */
class CreateAppReleases extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'platform'       => ['type' => 'VARCHAR', 'constraint' => 8],
            'latest_build'   => ['type' => 'INT', 'unsigned' => true],
            'latest_version' => ['type' => 'VARCHAR', 'constraint' => 20],
            'minimum_build'  => ['type' => 'INT', 'unsigned' => true, 'default' => 1],
            'message'        => ['type' => 'TEXT', 'null' => true],
            'update_url'     => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'updated_at'     => ['type' => 'DATETIME'],
        ]);
        $this->forge->addKey('platform', true);
        $this->forge->createTable('app_releases', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('app_releases', true);
    }
}
