<?php

use App\Models\User;
use App\Modules\Notifications\Models\MemberNotification;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;

beforeEach(function () {
    $this->caller = User::factory()->create();
    $this->own = createTenant($this->caller, 'Own');
    $this->other = createTenant(name: 'Other');

    // One id per route parameter. A new nested resource must be added here, or the tests below fail.
    $this->otherIds = [
        'member' => addMember($this->other, User::factory()->create())->id,
        'apiClient' => inTenant($this->other, fn () => ApiClient::factory()->create())->id,
        'workspace' => inTenant($this->other, fn () => Workspace::factory()->create())->id,
        'notification' => inTenant($this->other, fn () => MemberNotification::factory()->create())->id,
    ];
    $this->token = userToken($this->caller, Passport::scopeIds());
});

/**
 * Find every tenant route, so that new ones are covered without changing these tests.
 *
 * @return Collection<int, RegisteredRoute>
 */
function tenantRoutes(): Collection
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RegisteredRoute $route) => in_array('tenant', $route->parameterNames(), true))
        ->values();
}

/**
 * Call the route with the given tenant and the other tenant's nested ids.
 */
function expectNotFound(RegisteredRoute $route, Tenant $tenant): void
{
    $parameters = collect($route->parameterNames())
        ->mapWithKeys(fn (string $name) => [$name => $name === 'tenant' ? $tenant->id : test()->otherIds[$name]])
        ->all();
    $method = $route->methods()[0];
    $uri = str_replace('/api/v1', '', route($route->getName(), $parameters, absolute: false));

    expect(api($method, $uri, test()->token)->status())->toBe(404, "{$method} {$uri} must respond with 404");
}

/**
 * Read every row the tenant owns, from every table with a tenant_id column.
 *
 * @return array<string, list<object>>
 */
function rowsOf(Tenant $tenant): array
{
    $tables = DB::table('information_schema.columns')
        ->where(['table_schema' => 'public', 'column_name' => 'tenant_id'])
        ->orderBy('table_name')
        ->pluck('table_name')
        ->push('tenants');

    return inTenant($tenant, fn () => $tables
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderByRaw("{$table}::text")->get()->all()])
        ->all());
}

it('returns 404 for every route of another tenant', function () {
    expect(tenantRoutes())->not->toBeEmpty();

    tenantRoutes()->each(fn (RegisteredRoute $route) => expectNotFound($route, $this->other));
});

it('returns 404 when another tenant\'s record is used under the caller\'s own tenant', function () {
    $nestedRoutes = tenantRoutes()->filter(fn (RegisteredRoute $route) => count($route->parameterNames()) > 1);

    expect($nestedRoutes)->not->toBeEmpty();

    $nestedRoutes->each(fn (RegisteredRoute $route) => expectNotFound($route, $this->own));
});

it('leaves the other tenant\'s data unchanged', function () {
    $before = rowsOf($this->other);

    expect(array_filter($before))->toHaveCount(5);

    tenantRoutes()->each(function (RegisteredRoute $route) {
        expectNotFound($route, $this->other);

        if (count($route->parameterNames()) > 1) {
            expectNotFound($route, $this->own);
        }
    });

    expect(rowsOf($this->other))->toEqual($before);
});
