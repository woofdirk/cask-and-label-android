<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/** Cask & Label's own rules and limits (docs/spec/01-rights.md §5–6). Per value also in .env (`caskandlabel.…`). */
class CaskAndLabel extends BaseConfig
{
    /** G-6: an invite code works this many days after it was made. */
    public int $inviteCodeDays = 30;

    /** P-1: own groups (where I'm admin) without Premium. */
    public int $freeOwnGroups = 1;

    /** P-4: AI label scans per account per day (Europe/Brussels days), with Premium or the trial. */
    public int $aiScansPerDay = 30;

    /**
     * The AI label scan (02-api.md §8): the Claude model and its effort. Reading a label is plain extraction, so `low`
     * effort; the key is ANTHROPIC_API_KEY in .env. Per value also in .env (`caskandlabel.scanModel = …`).
     */
    public string $scanModel  = 'claude-opus-5-5';
    public string $scanEffort = 'low';

    /** One attempt, no retries: the phone has an answer (or `504 scan_timeout`) within 30 s. */
    public int $scanTimeoutSeconds = 25;
}
