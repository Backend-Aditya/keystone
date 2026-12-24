<?php

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->tenant = createTenant($this->user);
    $this->token = userToken($this->user, ['tenants:read', 'workspaces:read', 'clients:write']);
});

it('describes every kind of failure in the same format', function (string $method, string $uri, bool $signedIn, int $status, string $title) {
    Route::middleware('api')->get('/api/v1/duplicate', fn () => throw new UniqueConstraintViolationException('pgsql', 'insert', [], new Exception));

    api($method, str_replace('{own}', $this->tenant->id, $uri), $signedIn ? $this->token : null)
        ->assertStatus($status)
        ->assertHeader('Content-Type', 'application/vnd.api+json')
        ->assertJsonCount(1, 'errors')
        ->assertJsonPath('errors.0.status', (string) $status)
        ->assertJsonPath('errors.0.title', $title)
        ->assertJsonMissingPath('message');
})->with([
    'no token' => ['GET', '/tenants', false, 401, 'Unauthorized'],
    'missing scope' => ['GET', '/tenants/{own}/members', true, 403, 'Forbidden'],
    'unknown tenant' => ['GET', '/tenants/'.Str::uuid(), true, 404, 'Not Found'],
    'unknown route' => ['GET', '/nothing', true, 404, 'Not Found'],
    'malformed URL' => ['GET', '/%ff', true, 400, 'Bad Request'],
    'wrong method' => ['PUT', '/tenants', true, 405, 'Method Not Allowed'],
    'invalid text' => ['GET', '/tenants?name=%ff', true, 400, 'Bad Request'],
    'simultaneous duplicate' => ['GET', '/duplicate', true, 409, 'Conflict'],
]);

it('returns one error per validation failure', function () {
    $errors = api('POST', "/tenants/{$this->tenant->id}/api-clients", $this->token, ['scopes' => ['nope']])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/vnd.api+json')
        ->json('errors');

    expect($errors)->toBe([
        [
            'status' => '422',
            'title' => 'Unprocessable Content',
            'detail' => 'The name field is required.',
            'source' => ['pointer' => '/name'],
        ],
        [
            'status' => '422',
            'title' => 'Unprocessable Content',
            'detail' => 'The selected scopes.0 is invalid.',
            'source' => ['pointer' => '/scopes/0'],
        ],
    ]);
});

it('never reveals internals', function () {
    config(['app.debug' => true]);
    Route::middleware('api')->get('/api/v1/broken', fn () => throw new RuntimeException('secret SQL'));

    expect(api('GET', '/broken')->assertInternalServerError()->content())
        ->not->toContain('secret')
        ->not->toContain('RuntimeException');

    expect(api('GET', "/tenants/{$this->tenant->id}/workspaces/".Str::uuid(), $this->token)->assertNotFound()->content())
        ->not->toContain('App\\')
        ->not->toContain('Workspace');
});

it('leaves the OAuth endpoints in OAuth format', function () {
    requestMachineToken((string) Str::uuid(), 'wrong')->assertUnauthorized()->assertJsonPath('error', 'invalid_client');
});

it('still rolls back a request that fails', function () {
    Route::middleware(['api', 'principal', 'tenant'])->post('/api/v1/tenants/{tenant}/fails', function () {
        Workspace::factory()->create();

        throw new RuntimeException;
    });

    api('POST', "/tenants/{$this->tenant->id}/fails", $this->token)->assertInternalServerError();

    expect(app(TenantContext::class)->id())->toBeNull()
        ->and(inTenant($this->tenant, fn () => Workspace::query()->count()))->toBe(0);
});

it('states the JSON:API version in successful responses', function () {
    api('GET', '/tenants', $this->token)->assertOk()->assertJsonPath('jsonapi.version', '1.1');
});
