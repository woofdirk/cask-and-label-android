<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Webweaver\Core\Libraries\Sync\SyncColumns;

/**
 * Bottles, their back and box photos, and who holds them (docs/spec/01-rights.md §4, 02-api.md §5). From the Supabase
 * initial schema and `20261102200000`, `20261103100000`, `20261103130000`, `20261107200000`.
 *
 * Bottles are synced (03-sync.md): the phone makes the id, `SyncColumns` adds the edit and server times, and the
 * changes feed reads them by their creator. Lists (cask types, flavour words, …) are JSON arrays, always present
 * (`[]` when empty); `external_ids` is null until the catalog sets it. Photo files are the core's `files`: a row announces the file's SHA-256 first, the file follows
 * (`…_file_id` stays null until it's uploaded).
 */
class CreateBottles extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'                     => ['type' => 'CHAR', 'constraint' => 36],
            // Emptied when the creator's account goes and others' tastings keep the bottle (A-ACC-1).
            'created_by'             => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'name'                   => ['type' => 'VARCHAR', 'constraint' => 200],
            'brand'                  => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'distillery'             => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'kind'                   => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'country'                => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'region'                 => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'age_years'              => ['type' => 'TINYINT', 'unsigned' => true, 'null' => true],
            'vintage'                => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true],
            'abv'                    => ['type' => 'DECIMAL', 'constraint' => '4,1', 'null' => true],
            'volume_cl'              => ['type' => 'DECIMAL', 'constraint' => '6,1', 'null' => true],
            'cask_types'             => ['type' => 'JSON'],
            'cask_details'           => ['type' => 'JSON'],
            'features'               => ['type' => 'JSON'],
            'peated'                 => ['type' => 'TINYINT', 'constraint' => 1, 'null' => true],
            // One of Drankdozijn's four profiles.
            'flavor_profile'         => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'flavor_words'           => ['type' => 'JSON'],
            'description'            => ['type' => 'TEXT', 'null' => true],
            'barcode'                => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'label_text'             => ['type' => 'TEXT', 'null' => true],
            'place'                  => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'founded'                => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true],
            'owner'                  => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'website'                => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'article_url'            => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'sources'                => ['type' => 'JSON'],
            // Catalog only (R-BOT-4): never written by PUT /bottles/{id}, so it can't be required there; null = {}.
            'external_ids'           => ['type' => 'JSON', 'null' => true],
            'guide_price_eur'        => ['type' => 'DECIMAL', 'constraint' => '8,2', 'null' => true],
            'guide_price_updated_at' => ['type' => 'DATETIME', 'constraint' => 3, 'null' => true],
            'status'                 => ['type' => 'VARCHAR', 'constraint' => 8, 'default' => 'pending'],
            'visibility'             => ['type' => 'VARCHAR', 'constraint' => 8, 'default' => 'groups'],
            // The front label: announced by its SHA-256, then uploaded to PUT /bottles/{id}/label/file.
            'label_photo_sha256'     => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
            'label_photo_file_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ] + SyncColumns::fields());
        $this->forge->addKey('id', true);
        $this->forge->addKey(SyncColumns::changesIndex('created_by'));
        $this->forge->addKey('status');
        $this->forge->addKey('barcode');
        $this->forge->addKey('label_photo_file_id');
        $this->forge->addForeignKey('created_by', 'users', 'id', '', 'SET NULL');
        $this->forge->addForeignKey('label_photo_file_id', 'files', 'id', '', 'SET NULL');
        $this->forge->createTable('bottles', true, ['ENGINE' => 'InnoDB']);

        // Back label and box (at most 5 per bottle); the front label is on the bottle.
        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 36],
            'bottle_id'  => ['type' => 'CHAR', 'constraint' => 36],
            'kind'       => ['type' => 'VARCHAR', 'constraint' => 4],
            'text'       => ['type' => 'TEXT', 'null' => true],
            // Order in the bottle's `photos` list.
            'position'   => ['type' => 'TINYINT', 'unsigned' => true, 'default' => 0],
            'sha256'     => ['type' => 'CHAR', 'constraint' => 64],
            'file_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'constraint' => 3],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['bottle_id', 'position']);
        $this->forge->addKey('file_id');
        $this->forge->addForeignKey('bottle_id', 'bottles', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('file_id', 'files', 'id', '', 'SET NULL');
        $this->forge->createTable('bottle_photos', true, ['ENGINE' => 'InnoDB']);

        // "Fles van": the holder is the adder or one of the adder's group mates (R-HOL-2).
        $this->forge->addField([
            'bottle_id'  => ['type' => 'CHAR', 'constraint' => 36],
            'user_id'    => ['type' => 'INT', 'unsigned' => true],
            'added_by'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'constraint' => 3],
        ]);
        $this->forge->addKey(['bottle_id', 'user_id'], true);
        $this->forge->addKey('user_id');
        $this->forge->addKey('added_by');
        $this->forge->addForeignKey('bottle_id', 'bottles', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('added_by', 'users', 'id', '', 'SET NULL');
        $this->forge->createTable('bottle_holders', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        foreach (['bottle_holders', 'bottle_photos', 'bottles'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}
