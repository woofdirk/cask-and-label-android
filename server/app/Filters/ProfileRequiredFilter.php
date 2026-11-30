<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Webweaver\Core\Libraries\Http\ApiError;

/** Data routes need a profile (`PUT /me/profile` first): `403 profile_required` (02-api.md §3). After bearerAuth. */
class ProfileRequiredFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $userId = service('currentUser')->id();
        if ($userId !== null && db_connect()->table('profiles')->where('user_id', $userId)->countAllResults() > 0) {
            return null;
        }

        return ApiError::respond(service('response'), 403, 'profile_required');
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        return null;
    }
}
