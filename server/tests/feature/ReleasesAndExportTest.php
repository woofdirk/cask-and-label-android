<?php

namespace Tests\Feature;

use Tests\Support\ApiTestCase;
use Tests\Support\Cast;

/** `GET /releases/{platform}` (R-REL-1) and `GET /account/export` (02-api.md §3). */
final class ReleasesAndExportTest extends ApiTestCase
{
    public function testReleasesArePublic(): void
    {
        db_connect()->table('app_releases')->insert([
            'platform' => 'ios', 'latest_build' => 61, 'latest_version' => '0.61', 'minimum_build' => 45,
            'message' => null, 'update_url' => 'itms-beta://', 'updated_at' => '2026-11-30 12:00:00',
        ]);

        $body = $this->expect($this->api('GET', 'releases/ios'), 200);

        $this->assertSame(61, $body['latestBuild']);
        $this->assertSame('0.61', $body['latestVersion']);
        $this->assertSame(45, $body['minimumBuild']);
        $this->assertSame('itms-beta://', $body['updateUrl']);
        $this->assertSame('not_found', $this->expect($this->api('GET', 'releases/android'), 404)['error'], 'no row yet');
        $this->expect($this->api('GET', 'releases/windows'), 404);
    }

    public function testExport(): void
    {
        $c        = Cast::make();
        $response = $this->api('GET', 'account/export', [], $this->tokenFor($c->carol));

        $response->assertStatus(200);
        $this->assertStringStartsWith('attachment; filename="cask-and-label-export-', $response->response()->getHeaderLine('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->response()->getHeaderLine('Cache-Control'));
        $export = json_decode((string) $response->response()->getBody(), true);

        $this->assertSame('Carol', $export['profile']['displayName']);
        $this->assertSame(['Groep B'], array_column($export['groups'], 'name'));
        $this->assertEqualsCanonicalizing([$c->f2, $c->f3, $c->f6], array_column($export['bottles'], 'id'));
        $this->assertEqualsCanonicalizing([$c->t3, $c->t4], array_column($export['tastings'], 'id'));
        $this->assertArrayHasKey('premium', $export);
        $json = (string) $response->response()->getBody();
        $this->assertStringNotContainsString('password', $json);
        $this->assertStringNotContainsString('"user_id"', $json);
    }

    /** Also before the address is confirmed and without a profile: the right of access always works. */
    public function testExportWithoutProfile(): void
    {
        $user = \Tests\Support\Rows::user();
        db_connect()->table('users')->where('id', $user)->update(['email' => 'x@test.local', 'email_verified_at' => null]);

        $export = json_decode((string) $this->api('GET', 'account/export', [], $this->tokenFor($user))->response()->getBody(), true);

        $this->assertNull($export['profile']);
        $this->assertSame('x@test.local', $export['account']['email']);
    }
}
