<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Tests\RefreshTenantDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshTenantDatabase::class)
    ->in('Feature');

/**
 * Create a tenant with one owner. Pass a user to choose the owner.
 */
function createTenant(?User $owner = null, string $name = 'Acme'): Tenant
{
    $tenant = new Tenant(['name' => $name]);
    $tenant->id = $tenant->newUniqueId();

    return inTenant($tenant, function () use ($tenant, $owner): Tenant {
        $tenant->save();
        addMember($tenant, $owner ?? User::factory()->create(), TenantRole::Owner);

        return $tenant;
    });
}

function addMember(Tenant $tenant, User $user, TenantRole $role = TenantRole::Member): Membership
{
    return inTenant($tenant, fn () => Membership::factory()->for($user)->create(['role' => $role]));
}

/**
 * Run the callback with the given tenant active.
 *
 * @template TResult
 *
 * @param  Closure(): TResult  $callback
 * @return TResult
 */
function inTenant(Tenant $tenant, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenant->id, $callback);
}
