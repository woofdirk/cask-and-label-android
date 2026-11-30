<?php

namespace App\Controllers;

use App\Libraries\PremiumRules;
use Webweaver\Core\Controllers\PremiumController as CorePremiumController;

/** The core's Premium routes, with Cask & Label's fields in `premium` (free group, AI scans left; 02-api.md §8). */
class PremiumController extends CorePremiumController
{
    protected function premiumJson(array $user): array
    {
        return (new PremiumRules((int) $user['id']))->json();
    }
}
