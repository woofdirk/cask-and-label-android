<?php

namespace App\Controllers;

use App\Libraries\Input;
use App\Libraries\Tastings;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Uuid;

/** `PUT /tastings/{id}`, `DELETE /tastings/{id}` (docs/spec/02-api.md §6). */
class TastingsController extends AppController
{
    public function put(string $id): ResponseInterface
    {
        if (! Uuid::isValid($id)) {
            return $this->fail(404, 'not_found');
        }
        $in              = $this->input();
        [$cols, $errors] = Input::tasting($in);
        $editedAt        = Input::editedAt($in);
        if ($editedAt === null) {
            $errors['editedAt'] = 'invalid_field';
        }
        if ($errors !== []) {
            return $this->invalid($errors);
        }

        return $this->attempt(function () use ($id, $editedAt, $cols): ResponseInterface {
            $result = (new Tastings($this->visibility()))->put(strtolower($id), $editedAt, $cols);

            return $this->json($result['body'], $result['status']);
        });
    }

    /** Always `204`: also when it's missing, deleted before or someone else's (03-sync.md §3). */
    public function delete(string $id): ResponseInterface
    {
        (new Tastings($this->visibility()))->delete(strtolower($id));

        return $this->noContent();
    }
}
