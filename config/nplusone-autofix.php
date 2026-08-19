<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Warnings table
    |--------------------------------------------------------------------------
    |
    | The table the autofix command reads N+1 warnings from. Each row is
    | expected to expose at least `id`, `sql`, and `location` (an absolute
    | "path:line" string). This is the same table the companion detector
    | package (e.g. saasscaleup/laravel-n-plus-one-detector) writes to.
    |
    */

    'table' => env('NPLUSONE_AUTOFIX_TABLE', 'nplusone_warnings'),

    /*
    |--------------------------------------------------------------------------
    | Anthropic API
    |--------------------------------------------------------------------------
    |
    | Credentials and model used to ask Claude for a patch. These default to
    | the same ANTHROPIC_* env vars a Laravel app commonly already sets, so
    | no extra configuration is needed when one is present.
    |
    */

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-4-6'),
        'max_tokens' => (int) env('NPLUSONE_AUTOFIX_MAX_TOKENS', 4096),
    ],

    /*
    |--------------------------------------------------------------------------
    | Source roots
    |--------------------------------------------------------------------------
    |
    | Stored warning locations are absolute paths from whatever host recorded
    | them (production is often `/var/www/html/...`). When the fixer runs
    | elsewhere those paths won't exist, so the command re-anchors them on the
    | local project root by finding the first of these top-level segments.
    |
    */

    'source_roots' => ['app', 'routes', 'database', 'config', 'bootstrap', 'resources', 'tests', 'src'],

];
