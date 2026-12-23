<?php

namespace App\Modules\Workspaces\Policies;

use App\Models\User;
use App\Modules\Tenancy\Contracts\TenantAccess;
use App\Modules\Workspaces\Models\Workspace;

/**
 * The user is nullable because machine clients have none; TenantAccess covers both.
 */
final readonly class WorkspacePolicy
{
    public function __construct(private TenantAccess $access) {}

    public function create(?User $user): bool
    {
        return $this->access->canManage();
    }

    public function update(?User $user, Workspace $workspace): bool
    {
        return $this->access->canManage();
    }

    public function delete(?User $user, Workspace $workspace): bool
    {
        return $this->access->canManage();
    }
}
