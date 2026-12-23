<?php

namespace App\Modules\Tenancy\Services;

use App\Modules\Tenancy\Contracts\TenantAccess;
use App\Modules\Tenancy\Contracts\TenantRole;

final class CurrentTenantAccess implements TenantAccess
{
    private ?TenantRole $role = null;

    private bool $isMachineClient = false;

    public function grantToUser(TenantRole $role): void
    {
        $this->role = $role;
        $this->isMachineClient = false;
    }

    public function grantToMachineClient(): void
    {
        $this->role = null;
        $this->isMachineClient = true;
    }

    public function clear(): void
    {
        $this->role = null;
        $this->isMachineClient = false;
    }

    public function role(): ?TenantRole
    {
        return $this->role;
    }

    public function canManage(): bool
    {
        return $this->isMachineClient || in_array($this->role, [TenantRole::Owner, TenantRole::Admin], true);
    }
}
