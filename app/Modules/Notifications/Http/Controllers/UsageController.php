<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Http\Resources\TenantUsageResource;
use App\Modules\Notifications\Models\TenantUsage;
use App\Modules\Tenancy\Contracts\ApiUsage;
use App\Modules\Tenancy\Contracts\ReportReads;
use Illuminate\Support\Facades\Gate;

class UsageController extends Controller
{
    /**
     * Show how much the tenant has of each thing.
     */
    public function show(string $tenant, ApiUsage $apiUsage, ReportReads $reports): TenantUsageResource
    {
        Gate::authorize('viewAny', TenantUsage::class);

        return $reports->run(fn (string $connection) => new TenantUsageResource(
            TenantUsage::on($connection)->find($tenant) ?? (new TenantUsage)->forceFill(['tenant_id' => $tenant]),
            requestsToday: $apiUsage->today($connection),
            requestsThisMonth: $apiUsage->thisMonth($connection),
        ));
    }
}
