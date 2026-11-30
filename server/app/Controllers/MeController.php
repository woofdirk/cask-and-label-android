<?php

namespace App\Controllers;

use App\Libraries\AccountExport;
use App\Libraries\Failure;
use App\Libraries\MyData;
use App\Libraries\PremiumRules;
use App\Libraries\Profiles;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Auth\Users;
use Webweaver\Core\Libraries\Sync\EditTime;
use Webweaver\Core\Libraries\Uuid;

/** `GET /me`, `PUT /me/profile`, `PUT /me/free-group` (docs/spec/02-api.md §3, §4). */
class MeController extends AppController
{
    public function show(): ResponseInterface
    {
        return $this->json([
            'user'    => (new Users())->json(service('currentUser')->get()),
            'profile' => (new Profiles($this->userId()))->json(),
            'premium' => (new PremiumRules($this->userId()))->json(),
        ]);
    }

    /** `{displayName, adultConfirmedAt}`: R-PRO-2, R-PRO-3. */
    public function putProfile(): ResponseInterface
    {
        $input  = $this->input();
        $errors = [];
        $name   = self::text($input['displayName'] ?? null, 1, 40);
        if ($name === null) {
            $errors['displayName'] = 'invalid_field';
        }
        $adult = null;
        if (isset($input['adultConfirmedAt'])) {
            $adult = is_string($input['adultConfirmedAt']) ? EditTime::parse($input['adultConfirmedAt']) : null;
            if ($adult === null) {
                $errors['adultConfirmedAt'] = 'invalid_field';
            }
        }
        if ($errors !== []) {
            return $this->invalid($errors);
        }

        try {
            return $this->json(['profile' => (new Profiles($this->userId()))->put($name, $adult)]);
        } catch (Failure) {
            return $this->invalid(['adultConfirmedAt' => 'invalid_field']);
        }
    }

    /** `GET /me/data?cursor=&limit=`: the restore, in pages (default 100, at most 500). */
    public function data(): ResponseInterface
    {
        $limit = $this->request->getGet('limit');
        $limit = $limit === null ? 100 : (ctype_digit((string) $limit) ? (int) $limit : 0);
        if ($limit < 1 || $limit > 500) {
            return $this->invalid(['limit' => 'invalid_field']);
        }
        $page = (new MyData($this->visibility()))->restorePage($this->request->getGet('cursor'), $limit);

        return $page === null ? $this->invalid(['cursor' => 'invalid_field']) : $this->json($page);
    }

    /** `GET /me/changes?since=`: `410 reset_required` for a cursor older than the delete markers. */
    public function changes(): ResponseInterface
    {
        $since = $this->request->getGet('since');
        $page  = (new MyData($this->visibility()))->changes(is_string($since) ? $since : null);

        return $page === null ? $this->fail(410, 'reset_required') : $this->json($page);
    }

    /** `GET /account/export`: a JSON file of everything about me. Only signed in: always possible, like deleting. */
    public function export(): ResponseInterface
    {
        $body = json_encode((new AccountExport($this->visibility()))->build(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->response->setStatusCode(200)
            ->setContentType('application/json', 'UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="cask-and-label-export-' . gmdate('Y-m-d') . '.json"')
            ->setHeader('Cache-Control', 'no-store')
            ->setBody((string) $body);
    }

    /** `{groupId}`: P-3. */
    public function freeGroup(): ResponseInterface
    {
        $groupId = $this->input()['groupId'] ?? null;
        if (! is_string($groupId) || ! Uuid::isValid($groupId)) {
            return $this->invalid(['groupId' => 'invalid_field']);
        }

        return $this->attempt(function () use ($groupId): ResponseInterface {
            $rules = new PremiumRules($this->userId());
            $rules->chooseFreeGroup($groupId);

            return $this->json(['premium' => $rules->json()]);
        });
    }
}
