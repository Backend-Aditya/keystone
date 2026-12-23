<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantAccess;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Tenant;

final readonly class TenantPolicy
{
    public function __construct(private TenantAccess $access) {}

    public function delete(User $user, Tenant $tenant): bool
    {
        return $this->access->role() === TenantRole::Owner;
    }
}
