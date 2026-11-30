<?php

namespace App\Libraries\Scan;

/** Reads a bottle label from a photo. The real one asks Claude; tests use a fake (no network, no cost). */
interface LabelReader
{
    /**
     * @return array<string, array{value: mixed, confidence: float|int}> per bottle field (API names), as read
     *
     * @throws ScanFailure on a timeout or when the reader isn't available
     */
    public function read(string $jpeg): array;
}
