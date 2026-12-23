<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Http\Middleware\CheckToken;

const REDIRECT_URI = 'https://app.example.com/callback';

function createPublicClient(): Client
{
    return app(ClientRepository::class)->createAuthorizationCodeGrantClient('Example App', [REDIRECT_URI], confidential: false);
}

function authorizeUrl(Client $client, string $codeVerifier = 'verifier'): string
{
    return route('passport.authorizations.authorize', [
        'client_id' => $client->id,
        'redirect_uri' => REDIRECT_URI,
        'response_type' => 'code',
        'scope' => 'workspaces:read',
        'state' => 'client-state',
        'code_challenge' => strtr(rtrim(base64_encode(hash('sha256', $codeVerifier, true)), '='), '+/', '-_'),
        'code_challenge_method' => 'S256',
    ]);
}

/**
 * Complete the flow as the user and return the token endpoint's response.
 */
function approveAndExchange(User $user, Client $client): TestResponse
{
    $codeVerifier = Str::random(128);
    $props = test()->actingAs($user, 'web')->get(authorizeUrl($client, $codeVerifier))->assertOk()->inertiaProps();

    $redirect = test()->post(route('passport.authorizations.approve'), [
        'state' => $props['state'],
        'client_id' => $props['client']['id'],
        'auth_token' => $props['authToken'],
    ])->assertRedirectContains(REDIRECT_URI);

    parse_str((string) parse_url((string) $redirect->headers->get('Location'), PHP_URL_QUERY), $query);
    expect($query['state'])->toBe('client-state');

    return test()->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client->id,
        'redirect_uri' => REDIRECT_URI,
        'code_verifier' => $codeVerifier,
        'code' => $query['code'],
    ]);
}

it('shows the client name and requested scopes', function () {
    $this->actingAs(User::factory()->create())
        ->get(authorizeUrl(createPublicClient()))
        ->assertInertia(fn (Assert $page) => $page
            ->component('oauth/authorize')
            ->where('client.name', 'Example App')
            ->has('scopes', 1)
            ->where('scopes.0.id', 'workspaces:read')
            ->where('scopes.0.description', 'View workspaces')
            ->where('state', 'client-state'));
});

it('exchanges an approved request for a scoped token', function () {
    Route::prefix('api/v1')->middleware(['api', 'principal'])->group(function () {
        Route::get('test/read', fn () => 'ok')->middleware(CheckToken::using('workspaces:read'));
        Route::get('test/write', fn () => 'ok')->middleware(CheckToken::using('workspaces:write'));
    });

    $token = approveAndExchange(User::factory()->create(), createPublicClient())->assertOk()->json('access_token');

    api('GET', '/test/read', $token)->assertOk();
    api('GET', '/test/write', $token)->assertForbidden();
});

it('cannot refresh a token after it is revoked', function () {
    $client = createPublicClient();
    $tokens = approveAndExchange(User::factory()->create(), $client)->assertOk()->json();

    api('DELETE', '/token', $tokens['access_token'])->assertNoContent();

    $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $client->id,
        'refresh_token' => $tokens['refresh_token'],
    ])->assertBadRequest();
});

it('returns access_denied to the client when the user declines', function () {
    $props = $this->actingAs(User::factory()->create())->get(authorizeUrl(createPublicClient()))->inertiaProps();

    $this->delete(route('passport.authorizations.deny'), [
        'state' => $props['state'],
        'client_id' => $props['client']['id'],
        'auth_token' => $props['authToken'],
    ])->assertRedirectContains('error=access_denied');
});

it('sends guests to the login page', function () {
    $this->get(authorizeUrl(createPublicClient()))->assertRedirect(route('login'));
});

it('turns an Inertia visit into a full page load, so the browser can follow a redirect to the client', function () {
    $client = createPublicClient();
    $version = app(HandleInertiaRequests::class)->version(request());

    $response = $this->actingAs(User::factory()->create())
        ->get(authorizeUrl($client), ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
        ->assertConflict();

    expect($response->headers->get('X-Inertia-Location'))
        ->toStartWith(route('passport.authorizations.authorize'))
        ->toContain("client_id={$client->id}", 'state=client-state');
});
