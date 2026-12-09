<?php

namespace App\Providers;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

class BroadcastServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        Broadcast::routes([
            // This route sits outside the `api` group, so the stateful middleware is listed here to
            // start the website's session before the auth guards read it.
            'middleware' => [EnsureFrontendRequestsAreStateful::class, 'auth:sanctum,api'],
            'prefix' => 'api',
        ]);

        require base_path('routes/channels.php');
    }
}
