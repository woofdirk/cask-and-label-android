<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Groups, members, invite codes, profiles and catalog admins (docs/spec/01-rights.md §4). From the Supabase initial
 * schema, `20261103120000_invite_codes` and `20261108100000_tasting_evening`.
 *
 * Accounts are the core's `users`: app tables point at `users.id` (the internal number). The UUID of an account
 * (`users.public_id`, the Supabase user id after the move) is what the API shows. Old UUID invite tokens are not
 * ported (01-rights.md §7). Value checks (lengths, roles, the code alphabet) are done in PHP, not as CHECKs.
 */
class CreateGroups extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id'                 => ['type' => 'CHAR', 'constraint' => 36],
            'name'               => ['type' => 'VARCHAR', 'constraint' => 60],
            // Emptied when the creator's account goes; the group stays with its members.
            'created_by'         => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            // The tasting evening (A-EVE-1, A-EVE-2): counts as running for 12 hours after the start.
            'tasting_started_at' => ['type' => 'DATETIME', 'constraint' => 3, 'null' => true],
            'tasting_ended_at'   => ['type' => 'DATETIME', 'constraint' => 3, 'null' => true],
            'created_at'         => ['type' => 'DATETIME', 'constraint' => 3],
            // Any change to the group or its members (for the ETag of GET /groups).
            'updated_at'         => ['type' => 'DATETIME', 'constraint' => 6],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('created_by');
        $this->forge->addForeignKey('created_by', 'users', 'id', '', 'SET NULL');
        $this->forge->createTable('groups', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'group_id'  => ['type' => 'CHAR', 'constraint' => 36],
            'user_id'   => ['type' => 'INT', 'unsigned' => true],
            'role'      => ['type' => 'VARCHAR', 'constraint' => 6, 'default' => 'member'],
            // Microseconds: who joined first becomes admin when the last admin goes (A-GRP-6).
            'joined_at' => ['type' => 'DATETIME', 'constraint' => 6],
        ]);
        $this->forge->addKey(['group_id', 'user_id'], true);
        $this->forge->addKey('user_id');
        $this->forge->addForeignKey('group_id', 'groups', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('user_id', 'users', 'id', '', 'CASCADE');
        $this->forge->createTable('group_members', true, ['ENGINE' => 'InnoDB']);

        $this->forge->addField([
            'id'         => ['type' => 'CHAR', 'constraint' => 36],
            'group_id'   => ['type' => 'CHAR', 'constraint' => 36],
            // 6 characters from ABCDEFGHJKLMNPQRSTUVWXYZ23456789, upper case (A-INV-1).
            'code'       => ['type' => 'CHAR', 'constraint' => 6],
            'created_by' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'constraint' => 3],
            // inviteCodeDays after it was made (G-6).
            'expires_at' => ['type' => 'DATETIME', 'constraint' => 3],
            'revoked_at' => ['type' => 'DATETIME', 'constraint' => 3, 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('code');
        $this->forge->addKey('group_id');
        $this->forge->addKey('created_by');
        $this->forge->addForeignKey('group_id', 'groups', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('created_by', 'users', 'id', '', 'SET NULL');
        $this->forge->createTable('group_invites', true, ['ENGINE' => 'InnoDB']);

        // One per account, made by PUT /me/profile; data routes answer profile_required until it exists.
        $this->forge->addField([
            'user_id'            => ['type' => 'INT', 'unsigned' => true],
            'display_name'       => ['type' => 'VARCHAR', 'constraint' => 40],
            // The 18+ check of the first start; set once.
            'adult_confirmed_at' => ['type' => 'DATETIME', 'constraint' => 3],
            // P-3: the free group chosen once; null = the oldest own group.
            'free_group_id'      => ['type' => 'CHAR', 'constraint' => 36, 'null' => true],
            // When it was chosen: once per account, also after that group is gone.
            'free_group_chosen_at' => ['type' => 'DATETIME', 'constraint' => 3, 'null' => true],
            'created_at'         => ['type' => 'DATETIME', 'constraint' => 3],
            'updated_at'         => ['type' => 'DATETIME', 'constraint' => 6],
        ]);
        $this->forge->addKey('user_id', true);
        $this->forge->addKey('free_group_id');
        $this->forge->addForeignKey('user_id', 'users', 'id', '', 'CASCADE');
        $this->forge->addForeignKey('free_group_id', 'groups', 'id', '', 'SET NULL');
        $this->forge->createTable('profiles', true, ['ENGINE' => 'InnoDB']);

        // Set only directly in the database, never through the API (R-CAD-1).
        $this->forge->addField([
            'user_id' => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addKey('user_id', true);
        $this->forge->addForeignKey('user_id', 'users', 'id', '', 'CASCADE');
        $this->forge->createTable('catalog_admins', true, ['ENGINE' => 'InnoDB']);
    }

    public function down()
    {
        foreach (['catalog_admins', 'profiles', 'group_invites', 'group_members', 'groups'] as $table) {
            $this->forge->dropTable($table, true);
        }
    }
}
