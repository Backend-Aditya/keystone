<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Identity\Contracts\Principal;
use App\Modules\Identity\Contracts\PrincipalType;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Contracts\TenantEvents;
use App\Modules\Tenancy\Contracts\TenantEventType;
use App\Modules\Tenancy\Contracts\TenantPlan;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('tenants:plan {tenant : The id of the tenant} {plan : free, pro or enterprise}')]
#[Description('Change the plan of a tenant')]
class ChangeTenantPlan extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TenantContext $context, TenantEvents $events): int
    {
        $tenantId = $this->argument('tenant');
        $plan = TenantPlan::tryFrom($this->argument('plan'));

        if ($plan === null) {
            $this->components->error('Unknown plan. Use one of: '.implode(', ', array_column(TenantPlan::cases(), 'value')));

            return self::FAILURE;
        }

        if (! Str::isUuid($tenantId) || ! $context->run($tenantId, fn (): bool => $this->change($tenantId, $plan, $events))) {
            $this->components->error("There is no tenant [{$tenantId}].");

            return self::FAILURE;
        }

        $this->components->info("The tenant is on the {$plan->value} plan: {$plan->requestsPerMinute()} requests per minute.");

        return self::SUCCESS;
    }

    /**
     * @return bool false when the tenant does not exist
     */
    private function change(string $tenantId, TenantPlan $plan, TenantEvents $events): bool
    {
        $tenant = Tenant::query()->lockForUpdate()->find($tenantId);

        if ($tenant === null) {
            return false;
        }

        $previousPlan = $tenant->plan;

        if ($plan !== $previousPlan) {
            $tenant->forceFill(['plan' => $plan])->save();
            $events->record(
                TenantEventType::TenantPlanChanged,
                $tenant->id,
                ['plan' => $plan, 'previous_plan' => $previousPlan],
                new Principal(PrincipalType::System, 'console'),
            );
        }

        return true;
    }
}
