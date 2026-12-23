<?php

use App\Models\User;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Route;

const WORKSPACE_SCOPES = ['workspaces:read', 'workspaces:write'];

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}/workspaces";
});

it('creates a workspace', function () {
    $response = api('POST', $this->url, userToken($this->owner, WORKSPACE_SCOPES), ['name' => 'Design', 'slug' => 'design'])
        ->assertCreated()
        ->assertJsonPath('data.type', 'workspaces')
        ->assertJsonPath('data.attributes.name', 'Design')
        ->assertJsonPath('data.attributes.slug', 'design');

    $workspace = inTenant($this->tenant, fn () => Workspace::sole());

    expect($workspace->id)->toBe($response->json('data.id'))
        ->and($workspace->tenant_id)->toBe($this->tenant->id);
});

it('lists workspaces to a plain member', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create());
    inTenant(createTenant($member), fn () => Workspace::factory()->create());

    $response = api('GET', $this->url, userToken($member, WORKSPACE_SCOPES))->assertOk();

    expect($response->json('data.*.id'))->toBe([$workspace->id]);
});

it('shows a workspace', function () {
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create(['name' => 'Design']));

    api('GET', "{$this->url}/{$workspace->id}", userToken($this->owner, WORKSPACE_SCOPES))
        ->assertOk()
        ->assertJsonPath('data.attributes.name', 'Design');
});

it('renames a workspace', function () {
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create(['name' => 'Before']));

    api('PATCH', "{$this->url}/{$workspace->id}", userToken($this->owner, WORKSPACE_SCOPES), ['name' => 'After'])
        ->assertOk()
        ->assertJsonPath('data.attributes.name', 'After');

    expect(inTenant($this->tenant, fn () => $workspace->fresh()->name))->toBe('After');
});

it('refuses to change a slug', function () {
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create(['slug' => 'before']));

    api('PATCH', "{$this->url}/{$workspace->id}", userToken($this->owner, WORKSPACE_SCOPES), ['name' => 'Name', 'slug' => 'after'])
        ->assertJsonValidationErrors('slug');

    expect(inTenant($this->tenant, fn () => $workspace->fresh()->slug))->toBe('before');
});

it('deletes a workspace', function () {
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create());

    api('DELETE', "{$this->url}/{$workspace->id}", userToken($this->owner, WORKSPACE_SCOPES))->assertNoContent();

    expect(inTenant($this->tenant, fn () => Workspace::count()))->toBe(0);
});

it('returns 403 when a plain member writes', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create());
    $token = userToken($member, WORKSPACE_SCOPES);

    api('POST', $this->url, $token, ['name' => 'Design', 'slug' => 'design'])->assertForbidden();
    api('PATCH', "{$this->url}/{$workspace->id}", $token, ['name' => 'After'])->assertForbidden();
    api('DELETE', "{$this->url}/{$workspace->id}", $token)->assertForbidden();
});

it('lets a machine client with workspaces:write create a workspace', function () {
    $credentials = createMachineClient(WORKSPACE_SCOPES);
    inTenant($this->tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));

    api('POST', $this->url, machineToken($credentials, ['workspaces:write']), ['name' => 'Design', 'slug' => 'design'])->assertCreated();
});

it('returns 403 when a machine client writes with a read-only token', function () {
    $credentials = createMachineClient(WORKSPACE_SCOPES);
    inTenant($this->tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));

    api('POST', $this->url, machineToken($credentials, ['workspaces:read']), ['name' => 'Design', 'slug' => 'design'])->assertForbidden();
});

it('rejects an invalid slug', function (string $slug) {
    api('POST', $this->url, userToken($this->owner, WORKSPACE_SCOPES), ['name' => 'Design', 'slug' => $slug])
        ->assertJsonValidationErrors('slug');
})->with(['Design', 'de sign', '-design', 'design-', 'de--sign', str_repeat('a', 64)]);

it('rejects a slug already used in this tenant', function () {
    inTenant($this->tenant, fn () => Workspace::factory()->create(['slug' => 'design']));

    api('POST', $this->url, userToken($this->owner, WORKSPACE_SCOPES), ['name' => 'Design', 'slug' => 'design'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('slug');
});

it('allows the same slug in another tenant', function () {
    inTenant(createTenant(), fn () => Workspace::factory()->create(['slug' => 'design']));

    api('POST', $this->url, userToken($this->owner, WORKSPACE_SCOPES), ['name' => 'Design', 'slug' => 'design'])->assertCreated();
});

it('returns 409 when a simultaneous request has already taken the slug', function () {
    // Two inserts in one request reach the unique index the way a lost race does: after validation passed.
    Route::prefix('api/v1')->middleware(['api', 'principal', 'tenant'])->post('test/{tenant}/race', function () {
        Workspace::factory()->count(2)->create(['slug' => 'design']);
    });

    api('POST', "/test/{$this->tenant->id}/race", userToken($this->owner))->assertConflict();

    expect(inTenant($this->tenant, fn () => Workspace::count()))->toBe(0);
});
