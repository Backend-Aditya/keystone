<?php

use App\Models\User;
use App\Modules\Identity\Contracts\MachineClients;
use App\Modules\Identity\Contracts\MachineCredentials;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Tests\RefreshTenantDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshTenantDatabase::class)
    ->in('Feature');

/**
 * Create a tenant with one owner. Pass a user to choose the owner.
 */
function createTenant(?User $owner = null, string $name = 'Acme'): Tenant
{
    $tenant = new Tenant(['name' => $name]);
    $tenant->id = $tenant->newUniqueId();

    return inTenant($tenant, function () use ($tenant, $owner): Tenant {
        $tenant->save();
        addMember($tenant, $owner ?? User::factory()->create(), TenantRole::Owner);

        return $tenant;
    });
}

function addMember(Tenant $tenant, User $user, TenantRole $role = TenantRole::Member): Membership
{
    return inTenant($tenant, fn () => Membership::factory()->for($user)->create(['role' => $role]));
}

/**
 * Run the callback with the given tenant active.
 *
 * @template TResult
 *
 * @param  Closure(): TResult  $callback
 * @return TResult
 */
function inTenant(Tenant $tenant, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenant->id, $callback);
}

function userPrincipal(User $user): Principal
{
    return new Principal(PrincipalType::User, (string) $user->id);
}

/**
 * Read the events in the tenant's outbox, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function recordedEvents(Tenant $tenant): array
{
    return inTenant($tenant, fn () => DB::table('outbox')->orderBy('id')->pluck('payload'))
        ->map(fn (string $payload) => json_decode($payload, true, flags: JSON_THROW_ON_ERROR))
        ->all();
}

/**
 * Issue a real access token to a user.
 *
 * @param  list<string>  $scopes
 */
function userToken(User $user, array $scopes = []): string
{
    app(ClientRepository::class)->createPersonalAccessGrantClient('Tests', 'users');

    return $user->createToken('Tests', $scopes)->accessToken;
}

/**
 * Issue a real access token to a machine client through the token endpoint.
 *
 * @param  list<string>  $scopes
 */
function machineToken(MachineCredentials $credentials, array $scopes = []): string
{
    return requestMachineToken($credentials->clientId, $credentials->secret, $scopes)
        ->assertOk()
        ->json('access_token');
}

/**
 * @param  list<string>  $scopes
 */
function requestMachineToken(string $clientId, string $secret, array $scopes = []): TestResponse
{
    startNewRequest();

    return test()->postJson('/oauth/token', [
        'grant_type' => 'client_credentials',
        'client_id' => $clientId,
        'client_secret' => $secret,
        'scope' => implode(' ', $scopes),
    ]);
}

/**
 * Create a machine client that may request the given scopes.
 *
 * @param  list<string>  $scopes
 */
function createMachineClient(array $scopes = []): MachineCredentials
{
    return app(MachineClients::class)->create('Robot', $scopes);
}

/**
 * Drop state that lives for one request in production but would survive between requests in a test.
 */
function startNewRequest(): void
{
    Auth::forgetGuards();
    Once::flush();
}

/**
 * Send an API request, authenticated only by the given token.
 *
 * @param  array<string, mixed>  $data
 */
function api(string $method, string $uri, ?string $token = null, array $data = []): TestResponse
{
    startNewRequest();

    $test = $token === null ? test()->withoutToken() : test()->withToken($token);

    return $test->json($method, "/api/v1{$uri}", $data);
}
