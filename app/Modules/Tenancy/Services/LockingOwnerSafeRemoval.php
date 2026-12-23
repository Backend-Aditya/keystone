<?php

namespace App\Modules\Tenancy\Services;

use App\Models\User;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\OwnerSafeRemoval;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use Closure;
use Illuminate\Support\Facades\DB;

final readonly class LockingOwnerSafeRemoval implements OwnerSafeRemoval
{
    public function __construct(private TenantContext $context) {}

    public function remove(int $userId, Closure $delete): bool
    {
        return DB::transaction(function () use ($userId, $delete): bool {
            // Locking the user blocks new memberships, whose foreign key needs this row.
            User::query()->whereKey($userId)->lockForUpdate()->first();

            // Every tenant uses the same order, so that simultaneous deletions wait for each other instead of deadlocking.
            $tenantIds = $this->context->asPrincipal(
                new Principal(PrincipalType::User, (string) $userId),
                fn () => Membership::query()->orderBy('tenant_id')->pluck('tenant_id'),
            );

            foreach ($tenantIds as $tenantId) {
                if ($this->context->run($tenantId, fn (): bool => $this->isSoleOwner($userId))) {
                    return false;
                }
            }

            $delete();

            return true;
        });
    }

    /**
     * Lock the tenant's owners, and the user's own membership in case it is being promoted, then check who owns it.
     */
    private function isSoleOwner(int $userId): bool
    {
        $ownerIds = Membership::query()
            ->where(fn ($query) => $query->where('role', TenantRole::Owner)->orWhere('user_id', $userId))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->where('role', TenantRole::Owner)
            ->pluck('user_id');

        return $ownerIds->all() === [$userId];
    }
}
