<?php

namespace App\Modules\Workspaces;

use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Policies\WorkspacePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class WorkspacesServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        Gate::policy(Workspace::class, WorkspacePolicy::class);
    }
}
