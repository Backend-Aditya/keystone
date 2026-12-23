<?php

use App\Models\User;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\DB;

function userPrincipal(User $user): Principal
{
    return new Principal(PrincipalType::User, (string) $user->id);
}

it('clears the tenant when the callback finishes', function () {
    $tenant = createTenant();
    $context = app(TenantContext::class);

    expect($context->run($tenant->id, fn () => $context->id()))->toBe($tenant->id)
        ->and($context->id())->toBeNull()
        ->and(Tenant::count())->toBe(0);
});

it('clears the tenant and rolls back when the callback throws', function () {
    $tenant = createTenant(name: 'Before');
    $context = app(TenantContext::class);

    expect(fn () => $context->run($tenant->id, function () {
        Tenant::query()->update(['name' => 'After']);

        throw new RuntimeException('Failed.');
    }))->toThrow(RuntimeException::class, 'Failed.');

    expect($context->id())->toBeNull()
        ->and(Tenant::count())->toBe(0)
        ->and(inTenant($tenant, fn () => Tenant::sole()->name))->toBe('Before');
});

it('refuses to switch tenant inside a tenant', function () {
    $tenant = createTenant();
    $other = createTenant();

    expect(inTenant($tenant, fn () => inTenant($tenant, fn () => Tenant::count())))->toBe(1)
        ->and(fn () => inTenant($tenant, fn () => inTenant($other, fn () => null)))->toThrow(LogicException::class);
});

it('refuses to mix tenant and principal contexts', function () {
    $tenant = createTenant();
    $principal = userPrincipal(User::factory()->create());
    $context = app(TenantContext::class);

    expect(fn () => inTenant($tenant, fn () => $context->asPrincipal($principal, fn () => null)))->toThrow(LogicException::class)
        ->and(fn () => $context->asPrincipal($principal, fn () => inTenant($tenant, fn () => null)))->toThrow(LogicException::class);
});

it('throws when a tenant is required but none is active', function () {
    app(TenantContext::class)->requireId();
})->throws(LogicException::class);

it('lists only the principal\'s own tenants', function () {
    $user = User::factory()->create();
    $first = createTenant($user);
    $second = createTenant();
    addMember($second, $user);
    createTenant();

    $ids = app(TenantContext::class)->asPrincipal(userPrincipal($user), fn () => Tenant::pluck('id')->all());

    expect($ids)->toEqualCanonicalizing([$first->id, $second->id]);
});

it('lists a machine client\'s tenant until the client is revoked', function () {
    $tenant = createTenant();
    createTenant();
    $client = inTenant($tenant, fn () => ApiClient::factory()->create());
    $principal = new Principal(PrincipalType::Client, $client->oauth_client_id);
    $context = app(TenantContext::class);

    expect($context->asPrincipal($principal, fn () => Tenant::pluck('id')->all()))->toBe([$tenant->id]);

    inTenant($tenant, fn () => $client->update(['revoked_at' => now()]));

    expect($context->asPrincipal($principal, fn () => Tenant::count()))->toBe(0);
});

it('cannot write through a principal context', function () {
    $user = User::factory()->create();
    createTenant($user);

    $affected = app(TenantContext::class)->asPrincipal(
        userPrincipal($user),
        fn () => DB::update('update tenants set name = ?', ['Changed']),
    );

    expect($affected)->toBe(0);
});

it('shows only the current tenant\'s memberships to a user in two tenants', function () {
    $user = User::factory()->create();
    $tenant = createTenant($user);
    createTenant($user);

    app(TenantContext::class)->asPrincipal(userPrincipal($user), fn () => Tenant::count());

    expect(inTenant($tenant, fn () => Membership::pluck('tenant_id')->all()))->toBe([$tenant->id]);
});
