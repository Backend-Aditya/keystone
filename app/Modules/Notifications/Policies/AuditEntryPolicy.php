<?php

namespace App\Modules\Notifications\Policies;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantAccess;

final readonly class AuditEntryPolicy
{
    public function __construct(private TenantAccess $access) {}

    public function viewAny(?User $user): bool
    {
        return $this->access->canManage();
    }
}
