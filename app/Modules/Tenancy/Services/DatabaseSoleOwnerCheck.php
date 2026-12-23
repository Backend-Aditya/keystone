<?php

namespace App\Modules\Tenancy\Services;

use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\SoleOwnerCheck;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantRole;
use App\Modules\Tenancy\Models\Membership;

final readonly class DatabaseSoleOwnerCheck implements SoleOwnerCheck
{
    public function __construct(private TenantContext $context) {}

    public function isSoleOwnerOfAnyTenant(int $userId): bool
    {
        $ownedTenantIds = $this->context->asPrincipal(
            new Principal(PrincipalType::User, (string) $userId),
            fn () => Membership::query()->where('role', TenantRole::Owner)->pluck('tenant_id'),
        );

        return $ownedTenantIds->contains(fn (string $tenantId): bool => $this->context->run(
            $tenantId,
            fn (): bool => Membership::query()->where('role', TenantRole::Owner)->count() === 1,
        ));
    }
}
