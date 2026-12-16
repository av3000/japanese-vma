<?php

use App\Http\Controllers\OAuth\AuthorizationServerMetadataController;
use App\Infrastructure\Auth\Providers\PassportCurrentUserProvider;
use App\Mcp\Servers\MyStudyServer;
use App\Mcp\Servers\StudyServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

/*
|--------------------------------------------------------------------------
| MCP servers
|--------------------------------------------------------------------------
|
| laravel/mcp loads this file itself, outside the `web` and `api` route groups, so these routes
| carry neither CSRF protection nor a throttle until a server adds them. Both servers are
| registered only where `study_mcp.enabled` is true.
|
| `/mcp/study` is public and read-only. It never looks at a token, and the `mcp` limiter throttles
| it per client address.
|
| `/mcp/my-study` needs the sign-in of MCP-LISTS-03: the `mcp` guard accepts only the token an
| assistant is given when a learner allows it, and the `mcp-user` limiter throttles per learner.
| Its route name keeps the current-user provider on the `mcp` guard and off the admin flag.
|
*/

if (config('study_mcp.enabled')) {
    Mcp::web('/mcp/study', StudyServer::class)->middleware('throttle:mcp');

    Mcp::web('/mcp/my-study', MyStudyServer::class)
        ->name('mcp.my-study')
        ->middleware(['auth:'.PassportCurrentUserProvider::ASSISTANT_GUARD, 'throttle:mcp-user']);

    /*
    |--------------------------------------------------------------------------
    | Sign-in for assistants
    |--------------------------------------------------------------------------
    |
    | The package registers the discovery documents and `POST /oauth/register`. Its authorization
    | server document builds its addresses from the request's host, which behind the website's nginx
    | is the backend's, so the two routes below replace its authorization server documents with ones
    | that use the website's address. Registration is the package's, with a limit added: anyone can
    | reach it. A route registered later replaces one with the same method and path; the discovery
    | test checks that this still holds after a package update.
    |
    | Passport's own routes (`/oauth/authorize`, `/oauth/token`) are served as they are.
    |
    */
    Mcp::oauthRoutes();

    Route::get('/.well-known/oauth-authorization-server', AuthorizationServerMetadataController::class)
        ->name('mcp.oauth.authorization-server');

    Route::get('/.well-known/oauth-authorization-server/{path}', AuthorizationServerMetadataController::class)
        ->where('path', '.*')
        ->name('mcp.oauth.authorization-server.nested');

    Route::post('/oauth/register', OAuthRegisterController::class)
        ->middleware('throttle:mcp-register');
}
