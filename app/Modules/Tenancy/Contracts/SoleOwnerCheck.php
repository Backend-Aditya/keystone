<?php

namespace App\Modules\Tenancy\Contracts;

interface SoleOwnerCheck
{
    /**
     * Determine whether removing this user would leave any tenant without an owner.
     */
    public function isSoleOwnerOfAnyTenant(int $userId): bool;
}
