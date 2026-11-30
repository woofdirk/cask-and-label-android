<?php

namespace Tests\Support;

/**
 * The cast of the isolation tests, as in the 72 pgTAP tests (`supabase/tests/rls_isolation.test.sql` in the iOS
 * repo) and docs/spec/01-rights.md §9:
 *
 * - alice: admin of A · bob: member of A and B · carol: admin of B · dave: no group (joins B with a code)
 * - bottles: f1 approved (nobody's) · f2 carol's pending, tasted only in B, with a back photo · f3 carol's, untasted
 *   · f4 alice's, shared with her groups · f5 alice's private · f6 carol's, shared with her groups (the default)
 * - tastings: t1 alice/A on f1 · t2 bob/A on f1 · t3 carol/B on f2 · t4 carol/private on f1 · t5 bob/B on f2
 * - holders: bob holds f2 (added by carol)
 */
final class Cast
{
    public int $alice;
    public int $bob;
    public int $carol;
    public int $dave;

    public string $groupA;
    public string $groupB;

    public string $f1;
    public string $f2;
    public string $f3;
    public string $f4;
    public string $f5;
    public string $f6;
    public string $f2Photo;

    public string $t1;
    public string $t2;
    public string $t3;
    public string $t4;
    public string $t5;

    public static function make(): self
    {
        $c = new self();

        $c->alice = Rows::user('Alice');
        $c->bob   = Rows::user('Bob');
        $c->carol = Rows::user('Carol');
        $c->dave  = Rows::user('Dave');

        $c->groupA = Rows::group('Groep A', $c->alice, '2026-11-27 12:00:00.000');
        $c->groupB = Rows::group('Groep B', $c->carol, '2026-11-27 13:00:00.000');
        Rows::member($c->groupA, $c->alice, 'admin', '2026-11-27 12:00:00.000000');
        Rows::member($c->groupA, $c->bob, 'member', '2026-11-28 12:00:00.000000');
        Rows::member($c->groupB, $c->carol, 'admin', '2026-11-27 12:00:00.000000');
        Rows::member($c->groupB, $c->bob, 'member', '2026-11-28 12:00:00.000000');

        $c->f1 = Rows::bottle(null, 'Approved Single Malt 12', ['status' => 'approved']);
        $c->f2 = Rows::bottle($c->carol, 'Pending Islay Cask');
        $c->f3 = Rows::bottle($c->carol, 'Untasted Water Scan');
        $c->f4 = Rows::bottle($c->alice, 'Alice Shelf Bottle', ['visibility' => 'groups']);
        $c->f5 = Rows::bottle($c->alice, 'Alice Private Bottle', ['visibility' => 'private']);
        $c->f6 = Rows::bottle($c->carol, 'Carol Shelf Bottle');
        $c->f2Photo = Rows::photo($c->f2);

        $c->t1 = Rows::tasting($c->alice, $c->f1, $c->groupA, 16);
        $c->t2 = Rows::tasting($c->bob, $c->f1, $c->groupA, 14);
        $c->t3 = Rows::tasting($c->carol, $c->f2, $c->groupB, 18);
        $c->t4 = Rows::tasting($c->carol, $c->f1, null, 12);
        $c->t5 = Rows::tasting($c->bob, $c->f2, $c->groupB, 20);

        Rows::holder($c->f2, $c->bob, $c->carol);

        return $c;
    }

    /** @return array<string, int> */
    public function users(): array
    {
        return ['alice' => $this->alice, 'bob' => $this->bob, 'carol' => $this->carol, 'dave' => $this->dave];
    }

    /** @return array<string, string> */
    public function bottles(): array
    {
        return ['f1' => $this->f1, 'f2' => $this->f2, 'f3' => $this->f3, 'f4' => $this->f4, 'f5' => $this->f5, 'f6' => $this->f6];
    }
}
