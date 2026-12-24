<?php

use App\Models\User;
use App\Modules\Tenancy\Models\ApiClient;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = createTenant($this->owner);
    $this->url = "/tenants/{$this->tenant->id}";
    $this->token = userToken($this->owner, ['tenants:read', 'tenants:write', 'workspaces:read', 'workspaces:write']);
});

/**
 * Read the policy name, the available quota and the window from the RateLimit header.
 *
 * @return array{policy: string, available: int, window: int}
 */
function rateLimit(TestResponse $response): array
{
    expect(preg_match('/^"([a-z]+)";a=(\d+);w=(\d+)$/', (string) $response->headers->get('RateLimit'), $parts))->toBe(1);

    return ['policy' => $parts[1], 'available' => (int) $parts[2], 'window' => (int) $parts[3]];
}

it('states the limit of the tenant\'s plan in every response', function () {
    $response = api('GET', $this->url, $this->token)->assertOk()->assertHeader('RateLimit-Policy', '"free";q=60;w=60');

    expect(rateLimit($response))->toMatchArray(['policy' => 'free', 'available' => 59])
        ->and(rateLimit($response)['window'])->toBeBetween(1, 60);
});

it('refuses requests over the limit until the window ends', function () {
    foreach (range(1, 60) as $ignored) {
        $last = api('GET', $this->url, $this->token)->assertOk();
    }

    $refused = api('POST', "{$this->url}/workspaces", $this->token, ['name' => 'Design', 'slug' => 'design'])
        ->assertTooManyRequests()
        ->assertHeader('Content-Type', 'application/vnd.api+json')
        ->assertHeader('RateLimit-Policy', '"free";q=60;w=60')
        ->assertJsonPath('errors.0.title', 'Too Many Requests');

    expect(rateLimit($last)['available'])->toBe(0)
        ->and(rateLimit($refused)['available'])->toBe(0)
        ->and($refused->headers->get('Retry-After'))->toBe((string) rateLimit($refused)['window'])
        ->and(recordedEvents($this->tenant))->toBe([]);

    // Another tenant of the same user is not affected.
    $other = createTenant($this->owner, 'Other');
    api('GET', "/tenants/{$other->id}", $this->token)->assertOk();
});

it('shares one limit between everyone in the tenant', function () {
    $member = User::factory()->create();
    addMember($this->tenant, $member);
    $credentials = createMachineClient(['tenants:read']);
    inTenant($this->tenant, fn () => ApiClient::factory()->create(['oauth_client_id' => $credentials->clientId]));

    api('GET', $this->url, $this->token)->assertOk();
    api('GET', $this->url, userToken($member, ['tenants:read']))->assertOk();

    expect(rateLimit(api('GET', $this->url, machineToken($credentials, ['tenants:read']))->assertOk())['available'])->toBe(57);
});

it('counts the tenant\'s own failed requests', function () {
    $invalid = api('POST', "{$this->url}/workspaces", $this->token)->assertUnprocessable();
    $missing = api('GET', "{$this->url}/workspaces/{$this->tenant->id}", $this->token)->assertNotFound();
    $forbidden = api('GET', "{$this->url}/members", $this->token)->assertForbidden();

    expect(array_map(fn ($response) => rateLimit($response)['available'], [$invalid, $missing, $forbidden]))->toBe([59, 58, 57]);
});

it('does not let outsiders use up the limit', function () {
    $outsider = userToken(User::factory()->create(), ['tenants:read']);

    foreach (range(1, 3) as $ignored) {
        api('GET', $this->url, $outsider)->assertNotFound()->assertHeaderMissing('RateLimit');
    }

    expect(rateLimit(api('GET', $this->url, $this->token))['available'])->toBe(59);
});

it('limits each principal on routes without a tenant', function () {
    $other = userToken(User::factory()->create(), ['tenants:read']);

    api('GET', '/tenants', $this->token)->assertHeader('RateLimit-Policy', '"principal";q=60;w=60');

    expect(rateLimit(api('GET', '/tenants', $this->token)))->toMatchArray(['policy' => 'principal', 'available' => 58])
        ->and(rateLimit(api('GET', '/tenants', $other))['available'])->toBe(59);
});

it('limits every route that needs a token', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route) => in_array('principal', $route->gatherMiddleware(), true));

    expect($routes)->not->toBeEmpty();

    $routes->each(function (RegisteredRoute $route) {
        $limit = in_array('tenant', $route->parameterNames(), true) ? 'limit.tenant' : 'limit.principal';

        expect($route->gatherMiddleware())->toContain($limit);
    });
});

it('keeps working without limits while Redis is down', function () {
    Exceptions::fake();
    // The timeouts of production. Tests wait longer by default.
    config(['database.redis.limits' => ['port' => 1, 'timeout' => 0.5, 'read_timeout' => 0.5] + config('database.redis.limits')]);
    Redis::purge('limits');
    $startedAt = microtime(true);

    api('GET', $this->url, $this->token)->assertOk()->assertHeaderMissing('RateLimit');

    expect(microtime(true) - $startedAt)->toBeLessThan(2.0);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(RedisException::class);
});
