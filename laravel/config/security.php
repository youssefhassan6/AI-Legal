<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Content Security Policy
    |--------------------------------------------------------------------------
    |
    | Escape hatch for the CSP header only. The other four security headers are
    | always sent. Set CSP_ENABLED=false to relieve a policy problem found in
    | production without reverting the whole change.
    |
    */

    'csp_enabled' => (bool) env('CSP_ENABLED', true),

];
