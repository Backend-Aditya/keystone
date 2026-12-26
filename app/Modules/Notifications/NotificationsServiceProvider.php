<?php

namespace App\Modules\Notifications;

use App\Modules\Notifications\Console\RecountUsage;
use App\Modules\Notifications\Console\VerifyAudit;
use App\Modules\Notifications\Consumers\CountUsage;
use App\Modules\Notifications\Consumers\NotifyMembers;
use App\Modules\Notifications\Consumers\RecordActivity;
use App\Modules\Notifications\Consumers\RecordAudit;
use App\Modules\Notifications\Models\ActivityEntry;
use App\Modules\Notifications\Models\AuditEntry;
use App\Modules\Notifications\Models\MemberNotification;
use App\Modules\Notifications\Models\TenantUsage;
use App\Modules\Notifications\Policies\ActivityEntryPolicy;
use App\Modules\Notifications\Policies\AuditEntryPolicy;
use App\Modules\Notifications\Policies\MemberNotificationPolicy;
use App\Modules\Notifications\Policies\TenantUsagePolicy;
use App\Modules\Tenancy\Contracts\TenantEventHandlers;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class NotificationsServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(TenantEventHandlers $handlers): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        $handlers->register('activity', RecordActivity::class);
        $handlers->register('usage', CountUsage::class);
        $handlers->register('notifications', NotifyMembers::class);
        $handlers->register('audit', RecordAudit::class);

        $this->commands([RecountUsage::class, VerifyAudit::class]);

        Gate::policy(ActivityEntry::class, ActivityEntryPolicy::class);
        Gate::policy(AuditEntry::class, AuditEntryPolicy::class);
        Gate::policy(MemberNotification::class, MemberNotificationPolicy::class);
        Gate::policy(TenantUsage::class, TenantUsagePolicy::class);
    }
}
