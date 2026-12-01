<?php

namespace Config;

use Webweaver\Core\Config\WebweaverCore as CoreConfig;

/**
 * Cask & Label's settings of webweaver-api-core. Values decided in docs/spec/ (02-api.md, 01-rights.md).
 * Secrets are never here: they're in .env.
 */
class WebweaverCore extends CoreConfig
{
    public string $appName      = 'Cask & Label';
    public string $supportEmail = 'apps@webweaver.be';
    public string $mailAccent   = '#8A4B12';

    /** Version of this server (GET /v1/version); the deployed commit comes from app/BUILD. */
    public string $serverVersion = '0.1';

    /** Decided 29 Nov 2026 (Dirk): people open a whisky journal now and then (02-api.md §2). */
    public int $sessionIdleDays = 180;

    /** @var list<string> */
    public array $appleAudiences = ['be.webweaver.apps.caskandlabel.ios'];

    /** Sign in with Apple: revoking at account deletion (the key file is APPLE_SIGNIN_KEY_FILE in .env). Not secret. */
    public string $appleTeamId = '2TVGZQ4JXN';
    public string $appleKeyId  = 'W7S2V32529';

    /** 🔜 the web client id the Android app passes as `serverClientId`. @var list<string> */
    public array $googleAudiences = [];

    /** The app's own data of a deleted account, deepest first (01-rights.md A-ACC-1). */
    public array $accountDataErasers = [
        \App\Libraries\Erasers\TastingEraser::class,
        \App\Libraries\Erasers\BottleEraser::class,
        \App\Libraries\Erasers\HolderEraser::class,
        \App\Libraries\Erasers\MembershipEraser::class,
    ];

    /** @var array{apple?: list<string>, google?: list<string>} */
    public array $premiumProducts = [
        'apple' => [
            'be.webweaver.apps.caskandlabel.ios.premium.monthly',
            'be.webweaver.apps.caskandlabel.ios.premium.yearly',
        ],
        // 🔜 to be made in Play Console (02-api.md §8).
        'google' => [],
    ];
}
