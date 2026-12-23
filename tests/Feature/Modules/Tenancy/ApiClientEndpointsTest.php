<?php

use App\Models\User;
use App\Modules\Identity\Contracts\MachineCredentials;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\ApiClient;

const CLIENT_SCOPES = ['clients:read', 'clients:write'];

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}/api-clients";
});

it('returns the secret once, on creation', function () {
    $token = userToken($this->owner, CLIENT_SCOPES);

    $created = api('POST', $this->url, $token, ['name' => 'Billing', 'scopes' => ['tenants:read']])
        ->assertCreated()
        ->assertJsonPath('data.type', 'api_clients')
        ->assertJsonPath('data.attributes.name', 'Billing');
    $secret = $created->json('meta.client_secret');

    expect($secret)->toBeString()->not->toBeEmpty()
        ->and($created->json('data.attributes.client_id'))->toBeString();

    $list = api('GET', $this->url, $token)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.attributes.client_id', $created->json('data.attributes.client_id'));

    expect($list->content())->not->toContain($secret, 'secret');
});

it('creates credentials that work for this tenant only', function () {
    $created = api('POST', $this->url, userToken($this->owner, CLIENT_SCOPES), ['name' => 'Billing', 'scopes' => ['tenants:read']]);
    $token = machineToken(
        new MachineCredentials($created->json('data.attributes.client_id'), $created->json('meta.client_secret')),
        ['tenants:read'],
    );

    api('GET', "/tenants/{$this->tenant->id}", $token)->assertOk();
    api('GET', '/tenants/'.createTenant()->id, $token)->assertNotFound();
});

it('rejects scopes a machine may not hold', function () {
    api('POST', $this->url, userToken($this->owner, CLIENT_SCOPES), ['name' => 'Billing', 'scopes' => ['clients:write']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('scopes.0');

    expect(inTenant($this->tenant, fn () => ApiClient::count()))->toBe(0);
});

it('requires a name and at least one scope', function () {
    api('POST', $this->url, userToken($this->owner, CLIENT_SCOPES))->assertJsonValidationErrors(['name', 'scopes']);
});

it('stops working when revoked', function () {
    $userToken = userToken($this->owner, CLIENT_SCOPES);
    $created = api('POST', $this->url, $userToken, ['name' => 'Billing', 'scopes' => ['tenants:read']]);
    $credentials = new MachineCredentials($created->json('data.attributes.client_id'), $created->json('meta.client_secret'));
    $machineToken = machineToken($credentials, ['tenants:read']);

    api('DELETE', "{$this->url}/{$created->json('data.id')}", $userToken)->assertNoContent();

    api('GET', "/tenants/{$this->tenant->id}", $machineToken)->assertUnauthorized();
    requestMachineToken($credentials->clientId, $credentials->secret)->assertUnauthorized();
    api('GET', $this->url, $userToken)->assertOk()->assertJsonCount(0, 'data');
});

it('returns 403 for a plain member', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    $client = inTenant($this->tenant, fn () => ApiClient::factory()->create());
    $token = userToken($member, CLIENT_SCOPES);

    api('GET', $this->url, $token)->assertForbidden();
    api('POST', $this->url, $token, ['name' => 'Billing', 'scopes' => ['tenants:read']])->assertForbidden();
    api('DELETE', "{$this->url}/{$client->id}", $token)->assertForbidden();
});

it('lets an admin list clients', function () {
    $admin = User::factory()->create();
    addMember($this->tenant, $admin, TenantRole::Admin);

    api('GET', $this->url, userToken($admin, CLIENT_SCOPES))->assertOk();
});

it('returns 404 for another tenant\'s client', function () {
    $foreign = inTenant(createTenant($this->owner), fn () => ApiClient::factory()->create());

    api('DELETE', "{$this->url}/{$foreign->id}", userToken($this->owner, CLIENT_SCOPES))->assertNotFound();
});

it('returns 404 when revoking a client twice, and keeps the original revocation time', function () {
    $token = userToken($this->owner, CLIENT_SCOPES);
    $id = api('POST', $this->url, $token, ['name' => 'Billing', 'scopes' => ['tenants:read']])->json('data.id');
    $revokedAt = fn () => inTenant($this->tenant, fn () => ApiClient::query()->findOrFail($id)->revoked_at);

    api('DELETE', "{$this->url}/{$id}", $token)->assertNoContent();
    $original = $revokedAt();
    $this->travel(1)->minutes();
    api('DELETE', "{$this->url}/{$id}", $token)->assertNotFound();

    expect($revokedAt())->toEqual($original);
});
