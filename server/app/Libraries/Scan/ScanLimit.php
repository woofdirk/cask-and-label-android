<?php

namespace App\Libraries\Scan;

/** P-4: the daily scans are used up; [retryAfter] seconds until midnight Europe/Brussels. */
final class ScanLimit extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('scan_limit');
    }
}
