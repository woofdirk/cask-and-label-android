<?php

namespace App\Controllers;

use App\Libraries\Bottles;
use App\Libraries\Input;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Files\FileUpload;
use Webweaver\Core\Libraries\Uuid;

/** Bottles, their holders and photo files (docs/spec/02-api.md §5, 03-sync.md §3). */
class BottlesController extends AppController
{
    /** `PUT /bottles/{id}`: the full bottle, `holders`, `labelPhoto`, `photos`, `editedAt`. */
    public function put(string $id): ResponseInterface
    {
        if (! Uuid::isValid($id)) {
            return $this->fail(404, 'not_found');
        }
        $in             = $this->input();
        [$cols, $errors] = Input::bottle($in);
        $editedAt       = Input::editedAt($in);
        if ($editedAt === null) {
            $errors['editedAt'] = 'invalid_field';
        }
        $holders = self::holders($in['holders'] ?? [], $errors);
        $label   = self::label($in, $errors);
        $photos  = self::photos($in['photos'] ?? [], $errors);
        if ($errors !== []) {
            return $this->invalid($errors);
        }

        return $this->attempt(function () use ($id, $editedAt, $cols, $holders, $label, $photos): ResponseInterface {
            $result = $this->bottles()->put(strtolower($id), $editedAt, $cols, $holders, $label, $photos);

            return $this->json($result['body'], $result['status']);
        });
    }

    /** `GET /bottles/{id}`: R-BOT-1. */
    public function show(string $id): ResponseInterface
    {
        $bottle = $this->bottles()->get($id);

        return $bottle === null ? $this->fail(404, 'not_found') : $this->json(['bottle' => $bottle]);
    }

    /** `GET /bottles?q=`: 2–100 characters. */
    public function search(): ResponseInterface
    {
        $q = self::text($this->request->getGet('q'), 2, 100);
        if ($q === null) {
            return $this->invalid(['q' => 'invalid_field']);
        }

        return $this->json(['items' => $this->bottles()->search($q)]);
    }

    /** `DELETE /bottles/{id}`: `200 {result}`, or `204` when it's missing or not readable. */
    public function delete(string $id): ResponseInterface
    {
        $result = $this->bottles()->delete($id);

        return $result === null ? $this->noContent() : $this->json(['result' => $result]);
    }

    public function holdMe(string $id): ResponseInterface
    {
        return $this->attempt(function () use ($id): ResponseInterface {
            $this->bottles()->holdMe($id);

            return $this->noContent();
        });
    }

    public function unholdMe(string $id): ResponseInterface
    {
        $this->bottles()->unholdMe($id);

        return $this->noContent();
    }

    /** `PUT /bottles/{id}/label/file`: the JPEG, `X-Content-SHA256`. */
    public function labelFile(string $id): ResponseInterface
    {
        return $this->file($id, null);
    }

    /** `PUT /bottles/{id}/photos/{photoId}/file`. */
    public function photoFile(string $id, string $photoId): ResponseInterface
    {
        return $this->file($id, $photoId);
    }

    private function file(string $id, ?string $photoId): ResponseInterface
    {
        $bytes = (string) ($this->request->getBody() ?? '');
        $check = FileUpload::check($bytes, $this->request->getHeaderLine('X-Content-SHA256'));
        if ($check['error'] !== null) {
            return $this->fail($check['status'], $check['error']);
        }

        return $this->attempt(function () use ($id, $photoId, $bytes, $check): ResponseInterface {
            $this->bottles()->storeFile($id, $photoId, $bytes, $check['contentType']);

            return $this->noContent();
        });
    }

    private function bottles(): Bottles
    {
        return new Bottles($this->visibility());
    }

    /** @return list<string> */
    private static function holders(mixed $value, array &$errors): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 100) {
            $errors['holders'] = 'invalid_field';

            return [];
        }
        foreach ($value as $id) {
            if (! is_string($id) || ! Uuid::isValid($id)) {
                $errors['holders'] = 'invalid_field';

                return [];
            }
        }

        return array_values(array_unique(array_map('strtolower', $value)));
    }

    /** `labelPhoto: {sha256} | null` (missing = null). */
    private static function label(array $in, array &$errors): ?string
    {
        $value = $in['labelPhoto'] ?? null;
        if ($value === null) {
            return null;
        }
        $sha = is_array($value) ? self::sha256($value['sha256'] ?? null) : null;
        if ($sha === null) {
            $errors['labelPhoto'] = 'invalid_field';
        }

        return $sha;
    }

    /**
     * `photos: [{id, kind, text, sha256}]`: at most 5, `kind` back or box, distinct ids.
     *
     * @return list<array{id: string, kind: string, text: string|null, sha256: string}>
     */
    private static function photos(mixed $value, array &$errors): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 5) {
            $errors['photos'] = 'invalid_field';

            return [];
        }
        $out = [];
        foreach ($value as $photo) {
            $id   = is_array($photo) && is_string($photo['id'] ?? null) && Uuid::isValid($photo['id']) ? strtolower($photo['id']) : null;
            $kind = is_array($photo) && in_array($photo['kind'] ?? null, ['back', 'box'], true) ? $photo['kind'] : null;
            $sha  = is_array($photo) ? self::sha256($photo['sha256'] ?? null) : null;
            $text = is_array($photo) ? ($photo['text'] ?? null) : null;
            $text = is_string($text) ? (trim($text) === '' ? null : trim($text)) : $text;
            if ($id === null || $kind === null || $sha === null || ($text !== null && (! is_string($text) || mb_strlen($text) > 4000)) || isset($out[$id])) {
                $errors['photos'] = 'invalid_field';

                return [];
            }
            $out[$id] = ['id' => $id, 'kind' => $kind, 'text' => $text, 'sha256' => $sha];
        }

        return array_values($out);
    }

    private static function sha256(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-fA-F]{64}$/', $value) === 1 ? strtolower($value) : null;
    }
}
