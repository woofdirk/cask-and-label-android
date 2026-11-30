<?php

namespace App\Libraries;

/** A rule said no: the answer's status and error code (docs/spec/02-api.md §10). Controllers turn it into the answer. */
final class Failure extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $error)
    {
        parent::__construct($error);
    }

    public static function notFound(): self
    {
        return new self(404, 'not_found');
    }
}
