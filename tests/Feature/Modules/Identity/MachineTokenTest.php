<?php

use App\Modules\Identity\Contracts\MachineClients;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

beforeEach(function () {
    Route::prefix('api/v1')->middleware(['api', 'principal'])->group(function () {
        Route::get('test/principal', fn (Request $request) => [
            'type' => $request->attributes->get('principal')->type->value,
            'id' => $request->attributes->get('principal')->id,
        ]);
        Route::get('test/clients-write', fn () => 'ok')->middleware(CheckToken::using('clients:write'));
        Route::get('test/workspaces-read', fn () => 'ok')->middleware(CheckToken::using('workspaces:read'));
    });
});

it('issues a token that identifies the machine client', function () {
    $credentials = createMachineClient();

    api('GET', '/test/principal', machineToken($credentials))
        ->assertOk()
        ->assertExactJson(['type' => 'client', 'id' => $credentials->clientId]);
});

it('returns 401 for a wrong secret', function () {
    requestMachineToken(createMachineClient()->clientId, 'wrong')->assertUnauthorized();
});

it('does not grant scopes the client was not given', function (string $extraScope) {
    $token = machineToken(createMachineClient(['workspaces:read']), ['workspaces:read', $extraScope]);

    api('GET', '/test/workspaces-read', $token)->assertOk();
    api('GET', '/test/clients-write', $token)->assertForbidden();
})->with(['clients:write', '*']);

it('refuses to create a client with a scope reserved for users', function () {
    createMachineClient(['clients:write']);
})->throws(InvalidArgumentException::class);

it('returns 401 after the client is revoked', function () {
    $credentials = createMachineClient();
    $token = machineToken($credentials);

    api('GET', '/test/principal', $token)->assertOk();
    app(MachineClients::class)->revoke($credentials->clientId);

    api('GET', '/test/principal', $token)->assertUnauthorized();
    requestMachineToken($credentials->clientId, $credentials->secret)->assertUnauthorized();
});

it('revokes the current machine token', function () {
    $token = machineToken(createMachineClient());

    api('DELETE', '/token', $token)->assertNoContent();
    api('GET', '/test/principal', $token)->assertUnauthorized();
});
