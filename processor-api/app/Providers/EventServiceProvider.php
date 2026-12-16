<?php

namespace App\Providers;

use App\Infrastructure\Auth\Listeners\InvalidateCachedAdminFlag;
use App\Infrastructure\Auth\Listeners\RecordAssistantConnection;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Events\AccessTokenCreated;
use Spatie\Permission\Events\RoleAttached;
use Spatie\Permission\Events\RoleDetached;

class EventServiceProvider extends ServiceProvider
{
    /**
     * The event listener mappings for the application.
     *
     * @var array
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        RoleAttached::class => [
            InvalidateCachedAdminFlag::class,
        ],
        RoleDetached::class => [
            InvalidateCachedAdminFlag::class,
        ],
        AccessTokenCreated::class => [
            RecordAssistantConnection::class,
        ],
    ];

    /**
     * Register any events for your application.
     *
     * @return void
     */
    public function boot()
    {
        parent::boot();

        //
    }
}
