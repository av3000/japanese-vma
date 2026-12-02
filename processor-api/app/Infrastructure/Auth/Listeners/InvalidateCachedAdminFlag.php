<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Listeners;

use App\Infrastructure\Auth\Providers\PassportCurrentUserProvider;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Spatie\Permission\Events\RoleAttached;
use Spatie\Permission\Events\RoleDetached;

/**
 * Drops a user's cached admin flag whenever Spatie attaches or detaches one of their roles, so the
 * change reaches their very next request instead of waiting for the cache to expire.
 *
 * It runs after the surrounding transaction commits. Dropping the flag earlier would let a request
 * that lands before the commit cache the old roles again for the full cache lifetime.
 */
final class InvalidateCachedAdminFlag implements ShouldHandleEventsAfterCommit
{
    public function handle(RoleAttached|RoleDetached $event): void
    {
        PassportCurrentUserProvider::invalidateAdminFlag($event->model->getKey());
    }
}
