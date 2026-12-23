<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Contracts\TenantRole;
use Illuminate\Foundation\Http\FormRequest;

/**
 * @mixin FormRequest
 */
trait ReadsRole
{
    /**
     * Get the role from the input, or null when it is missing or invalid.
     */
    public function requestedRole(): ?TenantRole
    {
        $role = $this->input('role');

        return is_string($role) ? TenantRole::tryFrom($role) : null;
    }
}
