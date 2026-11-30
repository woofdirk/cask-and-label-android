<?php

namespace App\Libraries\Scan;

/** The scan didn't run: it took too long (`timeout`) or the AI service couldn't answer (`unavailable`). */
final class ScanFailure extends \RuntimeException
{
    public const TIMEOUT     = 'timeout';
    public const UNAVAILABLE = 'unavailable';

    public function __construct(public readonly string $reason, string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message !== '' ? $message : $reason, 0, $previous);
    }
}
