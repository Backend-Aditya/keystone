<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Console\ChangeTenantPlan;
use App\Modules\Tenancy\Console\ConsumeEvents;
use App\Modules\Tenancy\Console\FlushApiUsage;
use App\Modules\Tenancy\Console\PruneEvents;
use App\Modules\Tenancy\Console\RelayEvents;
use App\Modules\Tenancy\Console\ReplayDeadLetters;
use App\Modules\Tenancy\Contracts\ApiUsage;
use App\Modules\Tenancy\Contracts\OwnerSafeRemoval;
use App\Modules\Tenancy\Contracts\ReportReads;
use App\Modules\Tenancy\Contracts\TenantAccess;
use App\Modules\Tenancy\Contracts\TenantCache;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEventHandlers;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Events\DisposableKafkaConsumer;
use App\Modules\Tenancy\Events\OutboxTenantEvents;
use App\Modules\Tenancy\Metering\StoredApiUsage;
use App\Modules\Tenancy\Models\ApiClient;
use App\Modules\Tenancy\Models\Membership;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Policies\ApiClientPolicy;
use App\Modules\Tenancy\Policies\MembershipPolicy;
use App\Modules\Tenancy\Policies\TenantPolicy;
use App\Modules\Tenancy\Services\CurrentTenantAccess;
use App\Modules\Tenancy\Services\LockingOwnerSafeRemoval;
use App\Modules\Tenancy\Services\PostgresTenantContext;
use App\Modules\Tenancy\Services\RedisTenantCache;
use App\Modules\Tenancy\Services\ReplicaReportReads;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use RdKafka\KafkaConsumer;

class TenancyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, PostgresTenantContext::class);
        $this->app->scoped(CurrentTenantAccess::class);
        $this->app->scoped(TenantCache::class, RedisTenantCache::class);
        $this->app->bind(TenantAccess::class, CurrentTenantAccess::class);
        $this->app->bind(OwnerSafeRemoval::class, LockingOwnerSafeRemoval::class);
        $this->app->bind(ApiUsage::class, StoredApiUsage::class);
        $this->app->bind(ReportReads::class, ReplicaReportReads::class);
        $this->app->bind(TenantEvents::class, OutboxTenantEvents::class);
        $this->app->bind(KafkaConsumer::class, DisposableKafkaConsumer::class);
        // Holds no request state: it is filled once, while the application boots.
        $this->app->singleton(TenantEventHandlers::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        $this->commands([RelayEvents::class, ConsumeEvents::class, PruneEvents::class, ChangeTenantPlan::class, FlushApiUsage::class, ReplayDeadLetters::class]);

        Gate::policy(ApiClient::class, ApiClientPolicy::class);
        Gate::policy(Membership::class, MembershipPolicy::class);
        Gate::policy(Tenant::class, TenantPolicy::class);
    }
}
