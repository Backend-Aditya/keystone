<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

class CurrentTokenController extends Controller
{
    /**
     * Revoke the token that made this request, with its refresh token.
     */
    public function destroy(Request $request): Response
    {
        /** @var AccessToken<mixed> $accessToken */
        $accessToken = $request->attributes->get('access_token');

        $accessToken->revoke();

        Passport::refreshToken()->newQuery()
            ->where('access_token_id', $accessToken->oauth_access_token_id)
            ->update(['revoked' => true]);

        return response()->noContent();
    }
}
