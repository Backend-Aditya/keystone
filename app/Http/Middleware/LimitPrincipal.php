<?php

namespace App\Http\Middleware;

use App\Modules\Identity\Contracts\Principal;
use Illuminate\Http\Request;

/**
 * Limits each user or machine client on routes that belong to no tenant.
 */
class LimitPrincipal extends LimitRequests
{
    protected function limit(Request $request): array
    {
        $principal = Principal::fromRequest($request);

        return ['policy' => 'principal', 'key' => "{$principal->type->value}:{$principal->id}", 'quota' => 60];
    }
}
