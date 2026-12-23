<?php

namespace App\Modules\Tenancy\Policies;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantAccess;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;

/**
 * Owners and admins manage members, but only an owner can grant, change or remove the owner role.
 */
final readonly class MembershipPolicy
{
    public function __construct(private TenantAccess $access) {}

    public function create(User $user, TenantRole $role): bool
    {
        return $this->canManage($role);
    }

    public function update(User $user, Membership $membership, TenantRole $newRole): bool
    {
        return $this->canManage($membership->role) && $this->canManage($newRole);
    }

    public function delete(User $user, Membership $membership): bool
    {
        return $membership->user_id === $user->id || $this->canManage($membership->role);
    }

    private function canManage(TenantRole $role): bool
    {
        return $role === TenantRole::Owner
            ? $this->access->role() === TenantRole::Owner
            : $this->access->canManage();
    }
}
