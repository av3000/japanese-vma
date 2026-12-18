<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * The path to the "home" route for your application.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        //

        parent::boot();

        $this->configureRateLimiting();
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapApiRoutes();

        $this->mapWebRoutes();

        //
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        Route::middleware('web')
            ->namespace($this->namespace)
            ->group(base_path('routes/web.php'));
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
        Route::prefix('api')
            ->middleware('api')
            ->namespace($this->namespace)
            ->group(base_path('routes/api.php'));
    }

    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Stricter limit for public endpoints
        RateLimiter::for('public', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // The Header search counts (#383): its own bucket, so typing cannot use up `api`.
        RateLimiter::for('search-counts', function (Request $request) {
            return Limit::perMinute(60)->by(($request->user('sanctum') ?? $request->user('api'))?->id ?: $request->ip());
        });

        // The study MCP server: public and unauthenticated, so one bucket per client address.
        RateLimiter::for('mcp', function (Request $request) {
            return Limit::perMinute((int) config('study_mcp.rate_per_minute'))->by($request->ip());
        });

        // The signed-in MCP server: one bucket per learner, after the token has named them.
        RateLimiter::for('mcp-user', function (Request $request) {
            return Limit::perMinute((int) config('study_mcp.user_rate_per_minute'))
                ->by('mcp-user:'.($request->user('mcp')?->getAuthIdentifier() ?? $request->ip()));
        });

        // Registering an assistant is open to anyone, so it is limited by address.
        RateLimiter::for('mcp-register', function (Request $request) {
            return Limit::perHour((int) config('study_mcp.register_per_hour'))->by($request->ip());
        });
    }
}
