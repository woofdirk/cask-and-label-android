<?php

namespace App\Controllers;

use App\Libraries\Groups;
use App\Libraries\Snapshot;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Sync\Etag;

/** Groups, invite codes, leaving and the tasting evening (docs/spec/02-api.md §4, 01-rights.md §5). */
class GroupsController extends AppController
{
    /** `GET /groups`, with an ETag over the whole list. */
    public function index(): ResponseInterface
    {
        $items = $this->groups()->list();
        $etag  = Etag::of($items);
        $this->response->setHeader('ETag', $etag);
        if (Etag::matches($this->request, $etag)) {
            return $this->response->setStatusCode(304);
        }

        return $this->json(['items' => $items]);
    }

    /** `GET /groups/{id}/snapshot`, with its ETag (03-sync.md §5). */
    public function snapshot(string $groupId): ResponseInterface
    {
        return $this->attempt(function () use ($groupId): ResponseInterface {
            $snapshot = (new Snapshot($this->visibility()))->build($groupId);
            $etag     = Snapshot::etagOf($snapshot);
            $this->response->setHeader('ETag', $etag);
            if (Etag::matches($this->request, $etag)) {
                return $this->response->setStatusCode(304);
            }

            return $this->json($snapshot);
        });
    }

    /** `POST /groups {name}`: A-GRP-1, P-1. */
    public function create(): ResponseInterface
    {
        $name = self::text($this->input()['name'] ?? null, 1, 60);
        if ($name === null) {
            return $this->invalid(['name' => 'invalid_field']);
        }

        return $this->attempt(fn () => $this->json(['group' => $this->groups()->create($name)], 201));
    }

    public function invites(string $groupId): ResponseInterface
    {
        return $this->attempt(fn () => $this->json(['items' => $this->groups()->invites($groupId)]));
    }

    public function createInvite(string $groupId): ResponseInterface
    {
        return $this->attempt(fn () => $this->json(['invite' => $this->groups()->createInvite($groupId)], 201));
    }

    public function revokeInvite(string $groupId, string $inviteId): ResponseInterface
    {
        return $this->attempt(function () use ($groupId, $inviteId): ResponseInterface {
            $this->groups()->revokeInvite($groupId, $inviteId);

            return $this->noContent();
        });
    }

    /** `POST /invites/accept {code}`: A-INV-3. */
    public function accept(): ResponseInterface
    {
        $code = $this->input()['code'] ?? null;
        if (! is_string($code) || strlen($code) > 40) {
            return $this->invalid(['code' => 'invalid_field']);
        }

        return $this->attempt(fn () => $this->json(['group' => $this->groups()->accept($code)]));
    }

    /** `POST /groups/{id}/leave {keepAsPrivate}`: A-GRP-5. */
    public function leave(string $groupId): ResponseInterface
    {
        $keep = $this->input()['keepAsPrivate'] ?? null;
        if (! is_bool($keep)) {
            return $this->invalid(['keepAsPrivate' => 'invalid_field']);
        }

        return $this->attempt(function () use ($groupId, $keep): ResponseInterface {
            $this->groups()->leave($groupId, $keep);

            return $this->noContent();
        });
    }

    public function startEvening(string $groupId): ResponseInterface
    {
        return $this->attempt(fn () => $this->json(['group' => $this->groups()->startEvening($groupId)]));
    }

    public function stopEvening(string $groupId): ResponseInterface
    {
        return $this->attempt(fn () => $this->json(['group' => $this->groups()->stopEvening($groupId)]));
    }

    private function groups(): Groups
    {
        return new Groups($this->visibility());
    }
}
