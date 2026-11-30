<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;
use App\Libraries\Transaction;
use Tests\Support\Rows;
use Webweaver\Core\Libraries\Uuid;

/**
 * The tables and what the database itself guarantees (docs/spec/01-rights.md §4–5). Rights are the visibility
 * layer's job, not the schema's; these tests only pin the keys that the rules rely on.
 */
final class SchemaTest extends ApiTestCase
{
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
        $alice  = Rows::user();
        $bottle = Rows::bottle($alice);
        Rows::tasting($alice, $bottle);

        $this->expectException(\Throwable::class);
        db_connect()->table('bottles')->where('id', $bottle)->delete();
    }

    public function testDeletingAnAccountEmptiesCreatedByAndKeepsTheBottle(): void
    {
        $alice  = Rows::user();
        $bob    = Rows::user();
        $bottle = Rows::bottle($alice);
        Rows::tasting($bob, $bottle);

        db_connect()->table('users')->where('id', $alice)->delete();

        $row = db_connect()->table('bottles')->where('id', $bottle)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertNull($row['created_by']);
    }

    public function testDeletingAGroupMakesItsTastingsPrivateNeverDeletesThem(): void
    {
        $alice  = Rows::user();
        $group  = $this->groupOf($alice);
        $bottle = Rows::bottle($alice);
        $tasting = Rows::tasting($alice, $bottle, $group);

        db_connect()->table('groups')->where('id', $group)->delete();

        $row = db_connect()->table('tastings')->where('id', $tasting)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertNull($row['group_id']);
        $this->assertSame(0, db_connect()->table('group_members')->where('group_id', $group)->countAllResults());
    }

    public function testInviteCodesAreUnique(): void
    {
        $alice = Rows::user();
        $group = $this->groupOf($alice);
        Rows::invite($group, 'K7MQ2X');

        $this->expectException(\Throwable::class);
        Rows::invite($group, 'K7MQ2X');
    }

    public function testDeletingABottleTakesItsPhotosAndHolders(): void
    {
        $alice  = Rows::user();
        $bottle = Rows::bottle($alice);
        $db     = db_connect();
        $db->table('bottle_photos')->insert(['id' => Uuid::v4(), 'bottle_id' => $bottle, 'kind' => 'back', 'sha256' => str_repeat('a', 64), 'created_at' => Rows::NOW]);
        $db->table('bottle_holders')->insert(['bottle_id' => $bottle, 'user_id' => $alice, 'added_by' => $alice, 'created_at' => Rows::NOW]);

        $db->table('bottles')->where('id', $bottle)->delete();

        $this->assertSame(0, $db->table('bottle_photos')->countAllResults());
        $this->assertSame(0, $db->table('bottle_holders')->countAllResults());
    }

    public function testTextKeepsEmojiAndAccents(): void
    {
        $alice  = Rows::user();
        $bottle = Rows::bottle($alice, 'Caol Ila 12 – Ñ 🥃');

        $row = db_connect()->table('bottles')->where('id', $bottle)->get()->getRowArray();
        $this->assertSame('Caol Ila 12 – Ñ 🥃', $row['name']);
    }

    /** A failed statement inside an action throws and undoes the whole action (Transaction). */
    public function testAFailedStatementRollsTheActionBack(): void
    {
        $alice = Rows::user();
        try {
            Transaction::run(static function () use ($alice): void {
                Rows::group('Half', $alice);
                db_connect()->query('SELECT nope FROM `groups`');
            });
            $this->fail('no exception');
        } catch (\Throwable) {
        }

        $this->assertSame(0, db_connect()->table('groups')->where('name', 'Half')->countAllResults());

        // And the next write on this connection is stored, also through the core's SyncTable.
        $bottle = Rows::bottle($alice);
        (new \Webweaver\Core\Libraries\Sync\SyncTable('tastings', 'tasting'))->put(Uuid::v4(), $alice, Rows::NOW, [
            'bottle_id' => $bottle, 'score_half_steps' => 10, 'flavor_words' => '[]', 'tasted_at' => Rows::NOW,
        ]);
        $this->assertSame(1, db_connect()->table('tastings')->countAllResults());
    }

    private function groupOf(int $admin): string
    {
        $group = Rows::group('A', $admin);
        Rows::member($group, $admin, 'admin');

        return $group;
    }
}
