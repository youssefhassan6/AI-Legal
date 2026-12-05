<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Routes excluded from the manifest sent to the browser
    |--------------------------------------------------------------------------
    |
    | Every HTML response embeds Ziggy's route manifest, so without filtering an
    | anonymous visitor receives a complete map of the application — including the
    | developer panel and the signed file-storage routes.
    |
    | `except` rather than `only`: Ziggy ignores `except` entirely if `only` is
    | also set, and an `only` list would silently omit routes added later, breaking
    | the frontend quietly instead of loudly.
    |
    */

    'except' => [
        'dev.*',
        'storage.*',
        'sanctum.*',
    ],

];
