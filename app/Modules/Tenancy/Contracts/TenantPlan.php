<?php

namespace App\Modules\Tenancy\Contracts;

enum TenantPlan: string
{
    case Free = 'free';
    case Pro = 'pro';
    case Enterprise = 'enterprise';

    /**
     * How many requests everyone in the tenant can make together.
     */
    public function requestsPerMinute(): int
    {
        return match ($this) {
            self::Free => 60,
            self::Pro => 600,
            self::Enterprise => 6_000,
        };
    }
}
