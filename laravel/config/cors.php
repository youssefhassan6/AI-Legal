<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing
    |--------------------------------------------------------------------------
    |
    | Without this file Laravel's packaged default applies, which is
    | `allowed_origins => ['*']` on `api/*` and the Sanctum cookie route. That was
    | observable on the live site. It was not exploitable — no
    | Access-Control-Allow-Credentials accompanies it, so browsers neither attach
    | nor expose cookies cross-origin — but a wildcard on an admin API has no
    | reason to be there.
    |
    | `supports_credentials` stays false: the dashboard is same-origin and nothing
    | needs it. Enabling it while narrowing the origin would grant a capability
    | that does not exist today.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter([env('APP_URL')])),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
