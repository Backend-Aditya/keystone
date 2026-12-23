<?php

namespace App\Modules\Tenancy\Http\Middleware;

use App\Http\Middleware\LimitRequests;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Metering\RedisRequestMeter;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\Request;

/**
 * Limits everyone in a tenant together, by the tenant's plan. Runs after the "tenant" middleware, so outsiders do not count.
 */
class LimitTenant extends LimitRequests
{
    public function __construct(private readonly TenantContext $context, private readonly RedisRequestMeter $meter) {}

    protected function limit(Request $request): array
    {
        $tenant = Tenant::query()->findOrFail($this->context->requireId());

        return ['policy' => $tenant->plan->value, 'key' => "tenant:{$tenant->id}", 'quota' => $tenant->plan->requestsPerMinute()];
    }

    protected function accepted(Request $request): void
    {
        $this->meter->count($this->context->requireId());
    }
}
