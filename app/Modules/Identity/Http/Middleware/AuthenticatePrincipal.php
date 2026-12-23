<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\Contracts\ScopeAuthorizable;
use Laravel\Passport\Exceptions\AuthenticationException;
use Laravel\Passport\Guards\TokenGuard;
use Laravel\Passport\Http\Middleware\ValidateToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accepts user tokens and machine client tokens, and records which one made the request.
 */
class AuthenticatePrincipal extends ValidateToken
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$params): Response
    {
        // Passport also accepts a browser cookie, which stands for a login session and has no token to scope or revoke.
        if (! $request->bearerToken()) {
            throw new AuthenticationException;
        }

        Auth::shouldUse('api');

        $accessToken = $this->validateToken($request);

        $request->attributes->set('principal', $this->principal());
        $request->attributes->set('access_token', $accessToken);

        return $next($request);
    }

    protected function validate(ScopeAuthorizable $token, string ...$params): void
    {
        // Scopes are checked per route by CheckToken.
    }

    private function principal(): Principal
    {
        /** @var TokenGuard $guard */
        $guard = Auth::guard('api');

        if ($user = $guard->user()) {
            return new Principal(PrincipalType::User, (string) $user->getAuthIdentifier());
        }

        // A user token whose user was deleted still has a client, so only the grant type proves this is a machine.
        $client = $guard->client();

        if ($client?->hasGrantType('client_credentials')) {
            return new Principal(PrincipalType::Client, (string) $client->getKey());
        }

        throw new AuthenticationException;
    }
}
