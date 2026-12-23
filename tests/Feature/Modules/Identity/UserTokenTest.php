<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\ApiTokenCookieFactory;
use Laravel\Passport\Passport;

beforeEach(function () {
    Route::prefix('api/v1')->middleware(['api', 'principal'])->get('test/principal', fn (Request $request) => [
        'type' => $request->attributes->get('principal')->type->value,
        'id' => $request->attributes->get('principal')->id,
    ]);
});

it('identifies the user', function () {
    $user = User::factory()->create();

    api('GET', '/test/principal', userToken($user))
        ->assertOk()
        ->assertExactJson(['type' => 'user', 'id' => (string) $user->id]);
});

it('returns 401 without a token', function () {
    api('GET', '/test/principal')->assertUnauthorized();
});

it('returns 401 for a malformed token', function () {
    api('GET', '/test/principal', 'not-a-token')->assertUnauthorized();
});

it('returns 401 when the token\'s user was deleted', function () {
    $user = User::factory()->create();
    $token = userToken($user);
    $user->delete();

    api('GET', '/test/principal', $token)->assertUnauthorized();
});

it('revokes the current token', function () {
    $token = userToken(User::factory()->create());

    api('DELETE', '/token', $token)->assertNoContent();
    api('GET', '/test/principal', $token)->assertUnauthorized();
});

it('returns 401 for Passport\'s browser cookie, because the API accepts only bearer tokens', function () {
    $cookie = app(ApiTokenCookieFactory::class)->make(User::factory()->create()->id, 'csrf');

    $this->withCredentials()
        ->withCookie(Passport::cookie(), $cookie->getValue())
        ->withHeader('X-CSRF-TOKEN', 'csrf');

    api('GET', '/test/principal')->assertUnauthorized();
    api('DELETE', '/token')->assertUnauthorized();
});
