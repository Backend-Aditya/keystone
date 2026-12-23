<?php

namespace App\Modules\Tenancy\Services;

use App\Models\User;
use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\OwnerSafeRemoval;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;
use Closure;
use Illuminate\Support\Facades\DB;

final readonly class LockingOwnerSafeRemoval implements OwnerSafeRemoval
{
    public function __construct(private TenantContext $context, private TenantEvents $events) {}

    public function remove(int $userId, Closure $delete): bool
    {
        return DB::transaction(function () use ($userId, $delete): bool {
            // Locking the user blocks new memberships, whose foreign key needs this row.
            User::query()->whereKey($userId)->lockForUpdate()->first();

            // Every tenant uses the same order, so that simultaneous deletions wait for each other instead of deadlocking.
            $user = new Principal(PrincipalType::User, (string) $userId);
            $tenantIds = $this->context->asPrincipal(
                $user,
                fn () => Membership::query()->orderBy('tenant_id')->pluck('tenant_id'),
            );

            foreach ($tenantIds as $tenantId) {
                if ($this->context->run($tenantId, fn (): bool => $this->isSoleOwner($userId))) {
                    return false;
                }
            }

            // Only now is the deletion certain: a refusal above still commits this transaction.
            foreach ($tenantIds as $tenantId) {
                $this->context->run($tenantId, fn () => $this->recordRemoval($user));
            }

            $delete();

            return true;
        });
    }

    /**
     * Deleting the user removes the membership by a database cascade, which records no event itself.
     */
    private function recordRemoval(Principal $user): void
    {
        $membership = Membership::query()->where('user_id', $user->id)->first();

        if ($membership !== null) {
            $this->events->record(
                TenantEventType::MemberRemoved,
                $membership->id,
                ['user_id' => $membership->user_id],
                $user,
            );
        }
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
