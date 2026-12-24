<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Http\Resources\TenantUsageResource;
use App\Modules\Notifications\Models\TenantUsage;
use App\Modules\Tenancy\Contracts\ApiUsage;
use Illuminate\Support\Facades\Gate;

class UsageController extends Controller
{
    /**
     * Show how much the tenant has of each thing.
     */
    public function show(string $tenant, ApiUsage $apiUsage): TenantUsageResource
    {
        Gate::authorize('viewAny', TenantUsage::class);

        $usage = TenantUsage::query()->find($tenant) ?? (new TenantUsage)->forceFill(['tenant_id' => $tenant]);

        return new TenantUsageResource($usage, $apiUsage);
    }
}
