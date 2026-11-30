<?php

namespace App\Controllers;

use App\Libraries\Failure;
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
