<?php

namespace Tests\Support;

use Webweaver\Core\Libraries\Uuid;

/** Rows straight into the test database, for setting up a situation (not through the API). */
final class Rows
{
    public const NOW = '2026-11-30 12:00:00.000';

    /** An account with a profile; returns its `users.id`. */
    public static function user(?string $displayName = null): int
    {
        $db = db_connect();
        $db->table('users')->insert(['public_id' => Uuid::v4(), 'email_verified_at' => '2026-11-30 12:00:00', 'created_at' => '2026-11-30 12:00:00']);
        $id = (int) $db->insertID();
        if ($displayName !== null) {
            $db->table('profiles')->insert([
                'user_id' => $id, 'display_name' => $displayName, 'adult_confirmed_at' => self::NOW,
                'created_at' => self::NOW, 'updated_at' => self::NOW,
            ]);
        }

        return $id;
    }

    public static function group(string $name, ?int $createdBy, string $createdAt = self::NOW): string
    {
        $id = Uuid::v4();
        db_connect()->table('groups')->insert(['id' => $id, 'name' => $name, 'created_by' => $createdBy, 'created_at' => $createdAt, 'updated_at' => $createdAt]);

        return $id;
    }

    public static function member(string $group, int $user, string $role = 'member', string $joinedAt = self::NOW): void
    {
        db_connect()->table('group_members')->insert(['group_id' => $group, 'user_id' => $user, 'role' => $role, 'joined_at' => $joinedAt]);
    }

    public static function invite(string $group, string $code, ?int $createdBy = null, string $expiresAt = '2099-01-01 00:00:00.000'): string
    {
        $id = Uuid::v4();
        db_connect()->table('group_invites')->insert([
            'id' => $id, 'group_id' => $group, 'code' => $code, 'created_by' => $createdBy,
            'created_at' => self::NOW, 'expires_at' => $expiresAt,
        ]);

        return $id;
    }

    /** @param array<string, mixed> $fields extra columns (status, visibility, …) */
    public static function bottle(?int $createdBy, string $name = 'Lasanta', array $fields = [], ?string $id = null): string
    {
        $id ??= Uuid::v4();
        db_connect()->table('bottles')->insert($fields + [
            'id' => $id, 'created_by' => $createdBy, 'name' => $name,
            'cask_types' => '[]', 'cask_details' => '[]', 'features' => '[]', 'flavor_words' => '[]', 'sources' => '[]', 'external_ids' => '{}',
            'created_at' => self::NOW, 'edited_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return $id;
    }

    public static function photo(string $bottle, string $kind = 'back'): string
    {
        $id = Uuid::v4();
        db_connect()->table('bottle_photos')->insert(['id' => $id, 'bottle_id' => $bottle, 'kind' => $kind, 'sha256' => str_repeat('a', 64), 'created_at' => self::NOW]);

        return $id;
    }

    public static function holder(string $bottle, int $user, ?int $addedBy): void
    {
        db_connect()->table('bottle_holders')->insert(['bottle_id' => $bottle, 'user_id' => $user, 'added_by' => $addedBy, 'created_at' => self::NOW]);
    }

    public static function tasting(int $user, string $bottle, ?string $group = null, int $score = 15, ?string $id = null): string
    {
        $id ??= Uuid::v4();
        db_connect()->table('tastings')->insert([
            'id' => $id, 'bottle_id' => $bottle, 'user_id' => $user, 'group_id' => $group, 'score_half_steps' => $score,
            'flavor_words' => '[]', 'tasted_at' => self::NOW,
            'created_at' => self::NOW, 'edited_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return $id;
    }
}
