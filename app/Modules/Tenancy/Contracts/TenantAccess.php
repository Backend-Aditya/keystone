<?php

namespace App\Modules\Tenancy\Contracts;

/**
 * What the current principal may do in the active tenant.
 */
interface TenantAccess
{
    /**
     * The current user's role. Null for machine clients.
     */
    public function role(): ?TenantRole;

    /**
     * True for owners and admins, and for machine clients, whose limits are their scopes.
     */
    public function canManage(): bool;
}
