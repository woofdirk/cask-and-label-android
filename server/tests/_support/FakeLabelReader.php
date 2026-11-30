<?php

namespace Tests\Support;

use App\Libraries\Scan\LabelReader;
use App\Libraries\Scan\ScanFailure;

/** A label reader for tests: answers [fields], or fails with [failure]; records the photos it got. */
final class FakeLabelReader implements LabelReader
{
    /** @var list<string> */
    public array $photos = [];

    public function __construct(public array $fields = [], public ?string $failure = null)
    {
    }

    public function read(string $jpeg): array
    {
        $this->photos[] = $jpeg;
        if ($this->failure !== null) {
            throw new ScanFailure($this->failure);
        }

        return $this->fields;
    }
}
