<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

it('returns 404 for a tenant the user does not belong to', function () {
    $user = User::factory()->create();
    createTenant($user);
    $other = createTenant();

    api('GET', "/tenants/{$other->id}", userToken($user, ['tenants:read']))->assertNotFound();
});

it('returns 404 for a machine client of another tenant', function () {
    $own = createTenant();
    $other = createTenant();
    $credentials = createMachineClient(['tenants:read']);
    inTenant($own, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));
    $token = machineToken($credentials, ['tenants:read']);

    api('GET', "/tenants/{$own->id}", $token)->assertOk();
    api('GET', "/tenants/{$other->id}", $token)->assertNotFound();
});

it('returns 404 for a machine client revoked in the tenant', function () {
    $tenant = createTenant();
    $credentials = createMachineClient(['tenants:read']);
    inTenant($tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId, 'revoked_at' => now()]));

    api('GET', "/tenants/{$tenant->id}", machineToken($credentials, ['tenants:read']))->assertNotFound();
});

it('returns 404 for a tenant id that is not a UUID', function () {
    api('GET', '/tenants/1', userToken(User::factory()->create(), ['tenants:read']))->assertNotFound();
});

it('returns the same 404 body for an unknown and a forbidden tenant', function () {
    config(['app.debug' => false]);
    $token = userToken(User::factory()->create(), ['tenants:read']);

    $forbidden = api('GET', '/tenants/'.createTenant()->id, $token)->assertNotFound();
    $unknown = api('GET', '/tenants/'.Str::uuid7(), $token)->assertNotFound();

    expect($forbidden->json())->toBe($unknown->json());
});

it('rolls back writes when the request fails', function () {
    Route::prefix('api/v1')->middleware(['api', 'principal', 'tenant'])->post('test/{tenant}/fail', function () {
        Tenant::query()->update(['name' => 'After']);

        throw new RuntimeException('Failed.');
    });
    $user = User::factory()->create();
    $tenant = createTenant($user, 'Before');

    api('POST', "/test/{$tenant->id}/fail", userToken($user))->assertInternalServerError();

    expect(inTenant($tenant, fn () => Tenant::sole()->name))->toBe('Before');
});

it('does not carry the tenant into the next request', function () {
    $user = User::factory()->create();
    $tenant = createTenant($user);

    api('GET', "/tenants/{$tenant->id}", userToken($user, ['tenants:read']))->assertOk();

    expect(app(TenantContext::class)->id())->toBeNull()
        ->and(Tenant::count())->toBe(0);
});
