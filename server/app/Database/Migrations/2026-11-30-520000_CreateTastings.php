<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use Webweaver\Core\Libraries\Sync\SyncColumns;

/**
 * Tastings ("scores" in the app), synced like bottles (docs/spec/01-rights.md §4, 02-api.md §6, 03-sync.md).
 *
 * - A bottle with tastings can't be deleted (`RESTRICT`, as Supabase): R-BOT-5 keeps it for others' tastings.
 * - `group_id` null = private. A group is only deleted once nobody is left in it, and leaving makes one's tastings
 *   private or deletes them first (A-GRP-5), so `SET NULL` is only a safety net: a tasting never disappears with a
 *   group without a delete marker.
 */
class CreateTastings extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'               => ['type' => 'CHAR', 'constraint' => 36],
            'bottle_id'        => ['type' => 'CHAR', 'constraint' => 36],
            'user_id'          => ['type' => 'INT', 'unsigned' => true],
            'group_id'         => ['type' => 'CHAR', 'constraint' => 36, 'null' => true],
            // 2–20: 1–10 stars with halves.
            'score_half_steps' => ['type' => 'TINYINT', 'unsigned' => true],
            'nose'             => ['type' => 'TEXT', 'null' => true],
            'palate'           => ['type' => 'TEXT', 'null' => true],
            'finish'           => ['type' => 'TEXT', 'null' => true],
            'flavor_words'     => ['type' => 'JSON'],
            'price_paid_eur'   => ['type' => 'DECIMAL', 'constraint' => '8,2', 'null' => true],
            'tasted_at'        => ['type' => 'DATETIME', 'constraint' => 3],
        ] + SyncColumns::fields());
        $this->forge->addKey('id', true);
        $this->forge->addKey(SyncColumns::changesIndex('user_id'));
        $this->forge->addKey('group_id');
        $this->forge->addKey('bottle_id');
        $this->forge->addForeignKey('bottle_id', 'bottles', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('user_id', 'users', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('group_id', 'groups', 'id', '', 'SET NULL');
        $this->forge->createTable('tastings', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        $this->forge->dropTable('tastings', true);
    }
}
