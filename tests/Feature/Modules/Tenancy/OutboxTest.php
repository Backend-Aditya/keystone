<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}";
    $this->token = userToken($this->owner, Passport::scopeIds());
});

/**
 * Get the only recorded event without its metadata, after checking that metadata.
 *
 * @return array<string, mixed>
 */
function soleEvent(): array
{
    $events = recordedEvents(test()->tenant);

    expect($events)->toHaveCount(1);
    expect($events[0])
        ->id->toBeUuid()
        ->version->toBe(1)
        ->tenant_id->toBe(test()->tenant->id)
        ->actor->toEqual(['type' => 'user', 'id' => (string) test()->owner->id])
        ->and(Carbon::parse($events[0]['occurred_at'])->diffInSeconds(absolute: true))->toBeLessThan(60);

    return [$events[0]['type'], $events[0]['subject_id'], $events[0]['data']];
}

it('records tenant.created, then member.added for the owner', function () {
    $id = api('POST', '/tenants', $this->token, ['name' => 'New'])->assertCreated()->json('data.id');
    $this->tenant->id = $id;

    $events = recordedEvents($this->tenant);

    expect(array_column($events, 'type'))->toBe(['tenant.created', 'member.added'])
        ->and($events[0]['subject_id'])->toBe($id)
        ->and($events[0]['data'])->toBe(['name' => 'New'])
        ->and($events[1]['data'])->toEqual(['user_id' => $this->owner->id, 'role' => 'owner']);
});

it('keeps tenant.deleted after the tenant is gone', function () {
    api('DELETE', $this->url, $this->token)->assertNoContent();

    expect(soleEvent())->toBe(['tenant.deleted', $this->tenant->id, ['name' => 'Acme']]);
});

it('records member.added', function () {
    $user = User::factory()->create();

    $id = api('POST', "{$this->url}/members", $this->token, ['email' => $user->email, 'role' => 'admin'])->json('data.id');

    expect(soleEvent())->toEqual(['member.added', $id, ['user_id' => $user->id, 'role' => 'admin']]);
});

it('records member.role_changed', function () {
    $member = addMember($this->tenant, User::factory()->create());

    api('PATCH', "{$this->url}/members/{$member->id}", $this->token, ['role' => 'admin'])->assertOk();

    expect(soleEvent())->toEqual([
        'member.role_changed',
        $member->id,
        ['user_id' => $member->user_id, 'role' => 'admin', 'previous_role' => 'member'],
    ]);
});

it('records member.removed', function () {
    $member = addMember($this->tenant, User::factory()->create());

    api('DELETE', "{$this->url}/members/{$member->id}", $this->token)->assertNoContent();

    expect(soleEvent())->toBe(['member.removed', $member->id, ['user_id' => $member->user_id]]);
});

it('records api_client.created without the secret', function () {
    $response = api('POST', "{$this->url}/api-clients", $this->token, ['name' => 'Billing', 'scopes' => ['tenants:read']]);

    expect(soleEvent())->toBe(['api_client.created', $response->json('data.id'), ['name' => 'Billing']])
        ->and(json_encode(recordedEvents($this->tenant)))->not->toContain($response->json('meta.client_secret'));
});

it('records api_client.revoked', function () {
    $clientId = createMachineClient()->clientId;
    $id = inTenant($this->tenant, fn () => ApiClient::factory()->create(['name' => 'Billing', 'oauth_client_id' => $clientId]))->id;

    api('DELETE', "{$this->url}/api-clients/{$id}", $this->token)->assertNoContent();

    expect(soleEvent())->toBe(['api_client.revoked', $id, ['name' => 'Billing']]);
});

it('records workspace events', function (string $method, array $input, string $type, array $data) {
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create(['name' => 'Design', 'slug' => 'design']));
    $path = $method === 'POST' ? '' : "/{$workspace->id}";

    $response = api($method, "{$this->url}/workspaces{$path}", $this->token, $input)->assertSuccessful();
    $id = $method === 'POST' ? $response->json('data.id') : $workspace->id;

    expect(soleEvent())->toEqual([$type, $id, $data]);
})->with([
    'created' => ['POST', ['name' => 'Ops', 'slug' => 'ops'], 'workspace.created', ['name' => 'Ops', 'slug' => 'ops']],
    'renamed' => ['PATCH', ['name' => 'Brand'], 'workspace.renamed', ['name' => 'Brand', 'previous_name' => 'Design']],
    'deleted' => ['DELETE', [], 'workspace.deleted', ['name' => 'Design', 'slug' => 'design']],
]);

it('records nothing when an update changes nothing', function () {
    $member = addMember($this->tenant, User::factory()->create(), TenantRole::Admin);
    $workspace = inTenant($this->tenant, fn () => Workspace::factory()->create(['name' => 'Design']));

    api('PATCH', "{$this->url}/members/{$member->id}", $this->token, ['role' => 'admin'])->assertOk();
    api('PATCH', "{$this->url}/workspaces/{$workspace->id}", $this->token, ['name' => 'Design'])->assertOk();

    expect(recordedEvents($this->tenant))->toBe([]);
});

it('records nothing when the request fails after writing', function () {
    Event::listen('eloquent.created: '.Workspace::class, fn () => throw new RuntimeException('Failed.'));

    api('POST', "{$this->url}/workspaces", $this->token, ['name' => 'Ops', 'slug' => 'ops'])->assertServerError();

    expect(recordedEvents($this->tenant))->toBe([]);
});

it('returns 404 and records nothing when a simultaneous request removed the record first', function (string $table, Closure $create) {
    $id = inTenant($this->tenant, $create)->id;
    // Runs after the route model was found, and before the controller changes it.
    Gate::before(function () use ($table, $id) {
        DB::table($table)->where('id', $id)->delete();
    });

    $path = str_replace('_', '-', $table === 'memberships' ? 'members' : $table);
    api('DELETE', "{$this->url}/{$path}/{$id}", $this->token)->assertNotFound();

    expect(recordedEvents($this->tenant))->toBe([]);
})->with([
    'member' => ['memberships', fn () => addMember(test()->tenant, User::factory()->create())],
    'API client' => ['api_clients', fn () => ApiClient::factory()->create()],
    'workspace' => ['workspaces', fn () => Workspace::factory()->create()],
]);

it('cannot record an event without a tenant', function () {
    app(TenantEvents::class)->record(TenantEventType::TenantCreated, $this->tenant->id, [], userPrincipal($this->owner));
})->throws(LogicException::class, 'No tenant is active.');

it('does not let the app change or delete recorded events', function (string $sql) {
    expect(fn () => inTenant($this->tenant, fn () => DB::statement($sql)))
        ->toThrow(QueryException::class, 'permission denied');
})->with(["update outbox set type = 'x'", 'delete from outbox']);
