<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Contracts\TenantAccess;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Services\CurrentTenantAccess;
use App\Modules\Tenancy\Services\PostgresTenantContext;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(TenantContext::class, PostgresTenantContext::class);
        $this->app->scoped(CurrentTenantAccess::class);
        $this->app->bind(TenantAccess::class, CurrentTenantAccess::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');
    }
}
