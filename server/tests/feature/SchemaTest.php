<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;
use Webweaver\Core\Libraries\Uuid;

/**
 * The tables and what the database itself guarantees (docs/spec/01-rights.md §4–5). Rights are the visibility
 * layer's job, not the schema's; these tests only pin the keys that the rules rely on.
 */
final class SchemaTest extends ApiTestCase
{
    private const NOW = '2026-11-30 12:00:00.000';

    public function testAllTablesExist(): void
    {
        $db = db_connect();
        foreach (['profiles', 'groups', 'group_members', 'group_invites', 'catalog_admins', 'bottles', 'bottle_photos', 'bottle_holders', 'tastings', 'app_releases'] as $table) {
            $this->assertTrue($db->tableExists($table, false), $table);
        }
    }

    public function testSyncedTablesHaveTheSyncColumns(): void
    {
        $db = db_connect();
        foreach (['bottles', 'tastings'] as $table) {
            foreach (['id', 'created_at', 'edited_at', 'updated_at'] as $column) {
                $this->assertTrue($db->fieldExists($column, $table), "$table.$column");
            }
        }
    }

    public function testABottleWithATastingCannotBeDeleted(): void
    {
        $alice  = $this->user();
        $bottle = $this->bottle($alice);
        $this->tasting($alice, $bottle);

        $this->expectException(\Throwable::class);
        db_connect()->table('bottles')->where('id', $bottle)->delete();
    }

    public function testDeletingAnAccountEmptiesCreatedByAndKeepsTheBottle(): void
    {
        $alice  = $this->user();
        $bob    = $this->user();
        $bottle = $this->bottle($alice);
        $this->tasting($bob, $bottle);

        db_connect()->table('users')->where('id', $alice)->delete();

        $row = db_connect()->table('bottles')->where('id', $bottle)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertNull($row['created_by']);
    }

    public function testDeletingAGroupMakesItsTastingsPrivateNeverDeletesThem(): void
    {
        $alice  = $this->user();
        $group  = $this->group($alice);
        $bottle = $this->bottle($alice);
        $tasting = $this->tasting($alice, $bottle, $group);

        db_connect()->table('groups')->where('id', $group)->delete();

        $row = db_connect()->table('tastings')->where('id', $tasting)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertNull($row['group_id']);
        $this->assertSame(0, db_connect()->table('group_members')->where('group_id', $group)->countAllResults());
    }

    public function testInviteCodesAreUnique(): void
    {
        $alice = $this->user();
        $group = $this->group($alice);
        $this->invite($group, 'K7MQ2X');

        $this->expectException(\Throwable::class);
        $this->invite($group, 'K7MQ2X');
    }

    public function testDeletingABottleTakesItsPhotosAndHolders(): void
    {
        $alice  = $this->user();
        $bottle = $this->bottle($alice);
        $db     = db_connect();
        $db->table('bottle_photos')->insert(['id' => Uuid::v4(), 'bottle_id' => $bottle, 'kind' => 'back', 'sha256' => str_repeat('a', 64), 'created_at' => self::NOW]);
        $db->table('bottle_holders')->insert(['bottle_id' => $bottle, 'user_id' => $alice, 'added_by' => $alice, 'created_at' => self::NOW]);

        $db->table('bottles')->where('id', $bottle)->delete();

        $this->assertSame(0, $db->table('bottle_photos')->countAllResults());
        $this->assertSame(0, $db->table('bottle_holders')->countAllResults());
    }

    public function testTextKeepsEmojiAndAccents(): void
    {
        $alice  = $this->user();
        $bottle = $this->bottle($alice, 'Caol Ila 12 – Ñ 🥃');

        $row = db_connect()->table('bottles')->where('id', $bottle)->get()->getRowArray();
        $this->assertSame('Caol Ila 12 – Ñ 🥃', $row['name']);
    }

    private function user(): int
    {
        $db = db_connect();
        $db->table('users')->insert(['public_id' => Uuid::v4(), 'created_at' => '2026-11-30 12:00:00']);

        return (int) $db->insertID();
    }

    private function group(int $admin): string
    {
        $id = Uuid::v4();
        $db = db_connect();
        $db->table('groups')->insert(['id' => $id, 'name' => 'A', 'created_by' => $admin, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        $db->table('group_members')->insert(['group_id' => $id, 'user_id' => $admin, 'role' => 'admin', 'joined_at' => self::NOW]);

        return $id;
    }

    private function invite(string $group, string $code): void
    {
        db_connect()->table('group_invites')->insert(['id' => Uuid::v4(), 'group_id' => $group, 'code' => $code, 'created_at' => self::NOW, 'expires_at' => self::NOW]);
    }

    private function bottle(int $creator, string $name = 'Lasanta'): string
    {
        $id = Uuid::v4();
        db_connect()->table('bottles')->insert([
            'id' => $id, 'created_by' => $creator, 'name' => $name,
            'cask_types' => '[]', 'cask_details' => '[]', 'features' => '[]', 'flavor_words' => '[]', 'sources' => '[]', 'external_ids' => '{}',
            'created_at' => self::NOW, 'edited_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return $id;
    }

    private function tasting(int $user, string $bottle, ?string $group = null): string
    {
        $id = Uuid::v4();
        db_connect()->table('tastings')->insert([
            'id' => $id, 'bottle_id' => $bottle, 'user_id' => $user, 'group_id' => $group, 'score_half_steps' => 15,
            'flavor_words' => '[]', 'tasted_at' => self::NOW,
            'created_at' => self::NOW, 'edited_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return $id;
    }
}
