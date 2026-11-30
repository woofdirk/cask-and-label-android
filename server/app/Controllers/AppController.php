<?php

namespace App\Controllers;

use App\Libraries\Failure;
use App\Libraries\Visibility;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Controllers\ApiController;

/** Base of Cask & Label's controllers: rules say no by throwing a Failure, which becomes the error answer here. */
abstract class AppController extends ApiController
{
    /** @param callable(): ResponseInterface $work */
    protected function attempt(callable $work): ResponseInterface
    {
        try {
            return $work();
        } catch (Failure $failure) {
            return $this->fail($failure->status, $failure->error);
        }
    }

    protected function visibility(): Visibility
    {
        return Visibility::forCurrentUser();
    }

    protected function userId(): int
    {
        return (int) service('currentUser')->id();
    }

    /** A trimmed text of [min]–[max] characters, or null when it's missing, not text or the wrong length. */
    protected static function text(mixed $value, int $min, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value  = trim($value);
        $length = mb_strlen($value);

        return ($length >= $min && $length <= $max) ? $value : null;
    }

    protected function noContent(): ResponseInterface
    {
        return $this->response->setStatusCode(204);
    }
}
