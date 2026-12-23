<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Laravel\Passport\Client;

it('creates a tenant owned by the caller', function () {
    $user = User::factory()->create();

    $response = api('POST', '/tenants', userToken($user, ['tenants:write']), ['name' => 'Acme'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'tenants')
        ->assertJsonPath('data.attributes.name', 'Acme');

    $tenant = new Tenant;
    $tenant->id = $response->json('data.id');

    inTenant($tenant, function () use ($user) {
        $membership = Membership::sole();

        expect($membership->user_id)->toBe($user->id)
            ->and($membership->role)->toBe(TenantRole::Owner);
    });
});

it('requires a name', function () {
    api('POST', '/tenants', userToken(User::factory()->create(), ['tenants:write']))
        ->assertUnprocessable()
        ->assertInvalidFields('name');
});

it('returns 403 when a machine client creates a tenant', function () {
    // Machine clients cannot hold tenants:write, so give this one the scope directly.
    $credentials = createMachineClient();
    Client::query()->findOrFail($credentials->clientId)->forceFill(['scopes' => ['tenants:write']])->save();

    api('POST', '/tenants', machineToken($credentials, ['tenants:write']), ['name' => 'Acme'])->assertForbidden();
});

it('lists only the user\'s tenants', function () {
    $user = User::factory()->create();
    $first = createTenant($user);
    $second = createTenant();
    addMember($second, $user);
    createTenant();

    $response = api('GET', '/tenants', userToken($user, ['tenants:read']))->assertOk();

    expect($response->json('data.*.id'))->toEqualCanonicalizing([$first->id, $second->id]);
});

it('lists only the machine client\'s tenant', function () {
    $tenant = createTenant();
    createTenant();
    $credentials = createMachineClient(['tenants:read']);
    inTenant($tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));

    api('GET', '/tenants', machineToken($credentials, ['tenants:read']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $tenant->id);
});

it('shows a tenant to its member', function () {
    $user = User::factory()->create();
    $tenant = createTenant($user, 'Acme');

    api('GET', "/tenants/{$tenant->id}", userToken($user, ['tenants:read']))
        ->assertOk()
        ->assertJsonPath('data.id', $tenant->id)
        ->assertJsonPath('data.attributes.name', 'Acme');
});

it('returns 403 without the required scope', function () {
    $user = User::factory()->create();
    $tenant = createTenant($user);
    $token = userToken($user, ['workspaces:read']);

    api('GET', '/tenants', $token)->assertForbidden();
    api('POST', '/tenants', $token, ['name' => 'Acme'])->assertForbidden();
    api('GET', "/tenants/{$tenant->id}", $token)->assertForbidden();
});

it('deletes a tenant with everything in it, and disables its API clients', function () {
    $owner = User::factory()->create();
    $tenant = createTenant($owner);
    $credentials = createMachineClient(['tenants:read']);
    inTenant($tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));
    $machineToken = machineToken($credentials, ['tenants:read']);

    api('DELETE', "/tenants/{$tenant->id}", userToken($owner, ['tenants:write']))->assertNoContent();

    expect(inTenant($tenant, fn () => [Tenant::count(), Membership::count(), ApiClient::count()]))->toBe([0, 0, 0]);
    api('GET', '/tenants', $machineToken)->assertUnauthorized();
    requestMachineToken($credentials->clientId, $credentials->secret)->assertUnauthorized();
});

it('returns 403 when someone other than an owner deletes a tenant', function (TenantRole $role) {
    $tenant = createTenant();
    $user = User::factory()->create();
    addMember($tenant, $user, $role);

    api('DELETE', "/tenants/{$tenant->id}", userToken($user, ['tenants:write']))->assertForbidden();

    expect(inTenant($tenant, fn () => Tenant::count()))->toBe(1);
})->with([TenantRole::Admin, TenantRole::Member]);

it('returns 400 for text the database cannot store', function (string $name) {
    $token = userToken(User::factory()->create(), ['tenants:write']);

    $this->withToken($token)
        ->post('/api/v1/tenants', ['name' => $name], ['Accept' => 'application/json'])
        ->assertBadRequest()
        ->assertJsonPath('errors.0.detail', 'The request contains invalid UTF-8 or a null character.');
})->with(['invalid UTF-8' => "a\xFFb", 'null character' => "a\0b"]);
