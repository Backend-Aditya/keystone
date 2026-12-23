<?php

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->token = userToken($this->owner, ['tenants:read', 'tenants:write']);
});

it('raises the limit from the next request', function (string $plan, int $quota) {
    api('GET', "/tenants/{$this->tenant->id}", $this->token)->assertJsonPath('data.attributes.plan', 'free');

    $this->artisan('tenants:plan', ['tenant' => $this->tenant->id, 'plan' => $plan])->assertSuccessful();

    api('GET', "/tenants/{$this->tenant->id}", $this->token)
        ->assertJsonPath('data.attributes.plan', $plan)
        ->assertHeader('RateLimit-Policy', "\"{$plan}\";q={$quota};w=60");
})->with([['pro', 600], ['enterprise', 6000]]);

it('records the change as made by the system, once', function () {
    foreach (range(1, 2) as $ignored) {
        $this->artisan('tenants:plan', ['tenant' => $this->tenant->id, 'plan' => 'pro'])->assertSuccessful();
    }

    $events = recordedEvents($this->tenant);

    expect($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray([
            'type' => 'tenant.plan_changed',
            'subject_id' => $this->tenant->id,
            'actor' => ['type' => 'system', 'id' => 'console'],
        ])
        ->and($events[0]['data'])->toEqual(['plan' => 'pro', 'previous_plan' => 'free']);
});

it('refuses an unknown plan or tenant', function (?string $tenant, string $plan) {
    $this->artisan('tenants:plan', ['tenant' => $tenant ?? $this->tenant->id, 'plan' => $plan])->assertFailed();

    expect(recordedEvents($this->tenant))->toBe([]);
})->with([
    'unknown plan' => [null, 'gold'],
    'unknown tenant' => [(string) Str::uuid(), 'pro'],
    'malformed tenant' => ['x', 'pro'],
]);

it('does not let the API choose a plan', function () {
    api('POST', '/tenants', $this->token, ['name' => 'Acme'])
        ->assertCreated()
        ->assertJsonPath('data.attributes.plan', 'free');

    // openapi.yaml does not allow the field, so this request skips the check in api().
    startNewRequest();
    $this->withToken($this->token)->postJson('/api/v1/tenants', ['name' => 'Acme', 'plan' => 'enterprise'])
        ->assertCreated()
        ->assertJsonPath('data.attributes.plan', 'free');
});

it('refuses an unknown plan in the database too', function () {
    inTenant($this->tenant, fn () => DB::table('tenants')->update(['plan' => 'gold']));
})->throws(QueryException::class, 'tenants_plan_check');
