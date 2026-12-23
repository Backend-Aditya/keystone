<?php

namespace App\Modules\Notifications\Policies;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantAccess;

/**
 * Only managers and machine clients see usage, which reveals the number of API clients. The user is null for machine clients.
 */
final readonly class TenantUsagePolicy
{
    public function __construct(private TenantAccess $access) {}

    public function viewAny(?User $user): bool
    {
        return $this->access->canManage();
    }
}
