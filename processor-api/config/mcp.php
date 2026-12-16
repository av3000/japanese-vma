<?php

/*
|--------------------------------------------------------------------------
| laravel/mcp settings for the signed-in server (`/mcp/my-study`)
|--------------------------------------------------------------------------
|
| Published from the package so the defaults, which admit every redirect domain, are ours.
| The public server (`/mcp/study`) needs none of this: it never looks at a token.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Redirect Domains
    |--------------------------------------------------------------------------
    |
    | Where an assistant may be sent back with its authorization code. The package matches the
    | beginning of the address, and treats a localhost entry as "any port on the learner's own
    | computer" (RFC 8252). Registering another hosted assistant later is one more entry here.
    |
    */

    'redirect_domains' => [
        'https://claude.ai',
        'http://localhost',
        'http://127.0.0.1',
        'http://[::1]',
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed Custom Schemes
    |--------------------------------------------------------------------------
    |
    | Private-use schemes of desktop apps. None is allowed: Claude Code uses a loopback address.
    |
    */

    'custom_schemes' => [],

    /*
    |--------------------------------------------------------------------------
    | Authorization Server
    |--------------------------------------------------------------------------
    |
    | The website's address, with no trailing slash. The learner's session cookie belongs to the
    | website's host (ADR 0004), so the sign-in pages and the OAuth endpoints are reached through
    | the website, which hands these paths to the backend. The metadata an assistant reads names
    | this address as issuer, whichever host answers.
    |
    */

    'authorization_server' => rtrim((string) env('FRONTEND_URL', 'http://localhost:3000'), '/'),

];
