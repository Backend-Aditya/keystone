<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantCache;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Redis;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->token = userToken($this->owner, Passport::scopeIds());
    $this->url = "/tenants/{$this->tenant->id}";
});

/**
 * Read a value through the cache of the tenant.
 */
function remembered(Tenant $tenant, string $key, mixed $value): mixed
{
    return inTenant($tenant, fn () => app(TenantCache::class)->remember($key, fn () => $value));
}

/**
 * @return list<string> the queries on the table while the callback runs
 */
function queriesOn(string $table, Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    DB::disableQueryLog();

    return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, "from \"{$table}\"")));
}

it('reads the plan and a page of workspaces only once', function () {
    $read = fn () => api('GET', "{$this->url}/workspaces?page[size]=1", $this->token)->assertOk();
    inTenant($this->tenant, fn () => Workspace::factory()->count(2)->create());
    $first = $read();

    expect(queriesOn('workspaces', $read))->toBe([])
        ->and(queriesOn('tenants', $read))->toBe([])
        ->and($read()->getContent())->toBe($first->getContent())
        ->and($read()->headers->get('Content-Type'))->toBe($first->headers->get('Content-Type'));

    // Another page, size or host is another answer.
    $next = api('GET', substr((string) $first->json('links.next'), strlen(url('/api/v1'))), $this->token)->assertOk();
    expect($next->json('data.0.id'))->not->toBe($first->json('data.0.id'))
        ->and(api('GET', "{$this->url}/workspaces", $this->token)->json('data'))->toHaveCount(2);
});

it('never lets one caller change the page of another', function (string $query, array $body) {
    inTenant($this->tenant, fn () => Workspace::factory()->create(['name' => 'Design']));

    // Not with api(), because openapi.yaml does not describe sparse fields.
    startNewRequest();
    $this->withToken($this->token)->json('GET', "/api/v1{$this->url}/workspaces{$query}", $body)
        ->assertOk()
        ->assertJsonMissingPath('data.0.attributes.name');

    api('GET', "{$this->url}/workspaces", $this->token)
        ->assertOk()
        ->assertJsonPath('data.0.attributes.name', 'Design');
})->with([
    'in the query' => ['?fields[workspaces]=slug', []],
    'in the body' => ['', ['fields' => ['workspaces' => 'slug']]],
]);

it('does not let callers fill the cache', function (string $query) {
    $keys = fn () => Redis::connection('tenant_cache')->keys('*');
    api('GET', "{$this->url}/workspaces", $this->token)->assertOk();
    $before = $keys();

    api('GET', "{$this->url}/workspaces?{$query}", $this->token)->assertOk();

    // Not the number of keys, because those of earlier tests expire meanwhile.
    expect(array_values(array_diff($keys(), $before)))->toBe([]);
})->with(['unknown=1', 'page[cursor]='.(new Cursor(['id' => '01900000-0000-7000-8000-000000000000']))->encode()]);

it('shows every change to the workspaces at once', function () {
    $names = fn () => api('GET', "{$this->url}/workspaces", $this->token)->assertOk()->json('data.*.attributes.name');
    expect($names())->toBe([]);

    $id = api('POST', "{$this->url}/workspaces", $this->token, ['name' => 'Design', 'slug' => 'design'])->json('data.id');
    expect($names())->toBe(['Design']);

    api('PATCH', "{$this->url}/workspaces/{$id}", $this->token, ['name' => 'Brand'])->assertOk();
    expect($names())->toBe(['Brand']);

    api('DELETE', "{$this->url}/workspaces/{$id}", $this->token)->assertNoContent();
    expect($names())->toBe([]);
});

it('forgets after the commit, only for the tenant that changed, and not after a rollback', function () {
    $other = createTenant();
    remembered($this->tenant, 'key', 'old');
    remembered($other, 'key', 'other');

    $record = fn () => app(TenantEvents::class)->record(TenantEventType::WorkspaceCreated, 'id', [], userPrincipal($this->owner));

    rescue(fn () => inTenant($this->tenant, function () use ($record) {
        $record();

        throw new RuntimeException('Rolled back.');
    }), report: false);
    expect(remembered($this->tenant, 'key', 'new'))->toBe('old');

    inTenant($this->tenant, function () use ($record) {
        $record();
        expect(app(TenantCache::class)->remember('key', fn () => 'new'))->toBe('old');
    });

    expect(remembered($this->tenant, 'key', 'new'))->toBe('new')
        ->and(remembered($other, 'key', 'new'))->toBe('other');
});

it('needs an active tenant', function () {
    app(TenantCache::class)->remember('key', fn () => 'value');
})->throws(LogicException::class);

it('never caches access', function () {
    $member = User::factory()->create();
    $membership = addMember($this->tenant, $member, TenantRole::Admin);
    $memberToken = userToken($member, Passport::scopeIds());
    $credentials = createMachineClient(['workspaces:read']);
    $client = inTenant($this->tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));
    $machineToken = machineToken($credentials, ['workspaces:read']);
    $read = fn (string $token) => api('GET', "{$this->url}/workspaces", $token);
    $read($memberToken)->assertOk();
    $read($machineToken)->assertOk();

    // Changed behind the cache's back, so nothing was forgotten.
    inTenant($this->tenant, fn () => Membership::query()->whereKey($membership->id)->update(['role' => TenantRole::Member]));
    api('POST', "{$this->url}/workspaces", $memberToken, ['name' => 'Design', 'slug' => 'design'])->assertForbidden();

    inTenant($this->tenant, fn () => Membership::query()->whereKey($membership->id)->delete());
    inTenant($this->tenant, fn () => ApiClient::query()->whereKey($client->id)->update(['revoked_at' => now()]));
    $read($memberToken)->assertNotFound();
    $read($machineToken)->assertNotFound();
});

it('applies a new plan to the next request', function () {
    $policy = fn () => api('GET', $this->url, $this->token)->assertOk()->headers->get('RateLimit-Policy');
    expect($policy())->toBe('"free";q=60;w=60');

    $this->artisan('tenants:plan', ['tenant' => $this->tenant->id, 'plan' => 'pro'])->assertSuccessful();

    expect($policy())->toBe('"pro";q=600;w=60');
});

it('keeps values for a minute at most', function () {
    remembered($this->tenant, 'key', 'value');
    $connection = Redis::connection('tenant_cache');
    $prefix = (string) config('database.redis.options.prefix');
    $keys = array_filter($connection->keys('*:key'), fn (string $key) => str_starts_with($key, $prefix));

    expect($keys)->not->toBeEmpty();

    foreach ($keys as $key) {
        expect($connection->ttl(substr($key, strlen($prefix))))->toBeBetween(1, 60);
    }
});

it('can be turned off', function () {
    config(['cache.tenant_seconds' => 0]);
    remembered($this->tenant, 'key', 'old');

    expect(remembered($this->tenant, 'key', 'new'))->toBe('new');
});

it('reads and writes without the cache while Redis is down', function () {
    Exceptions::fake();
    $down = ['port' => 1, 'timeout' => 0.5, 'read_timeout' => 0.5];
    config(['database.redis.limits' => $down + config('database.redis.limits')]);
    config(['database.redis.tenant_cache' => $down + config('database.redis.tenant_cache')]);
    Redis::purge('limits');
    Redis::purge('tenant_cache');
    app()->forgetScopedInstances();
    $startedAt = microtime(true);

    api('GET', "{$this->url}/workspaces", $this->token)->assertOk();
    expect(microtime(true) - $startedAt)->toBeLessThan(2.0);

    api('POST', "{$this->url}/workspaces", $this->token, ['name' => 'Design', 'slug' => 'design'])->assertCreated();
    api('GET', "{$this->url}/workspaces", $this->token)->assertOk()->assertJsonPath('data.*.attributes.name', ['Design']);
    Exceptions::assertReported(RedisException::class);
});
