<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantAccess;
use App\Modules\Tenancy\Models\ApiClient;

/**
 * Owners and admins manage API clients.
 */
final readonly class ApiClientPolicy
{
    public function __construct(private TenantAccess $access) {}

    public function viewAny(User $user): bool
    {
        return $this->access->canManage();
    }

    public function create(User $user): bool
    {
        return $this->access->canManage();
    }

    public function delete(User $user, ApiClient $apiClient): bool
    {
        return $this->access->canManage();
    }
}
