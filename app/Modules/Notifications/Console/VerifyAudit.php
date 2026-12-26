<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Audit\AuditChain;
use App\Modules\Tenancy\Contracts\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

#[Signature('audit:verify {tenant? : The id of one tenant. Checks every tenant by default}')]
#[Description('Check that no audit log was changed')]
class VerifyAudit extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(TenantContext $context, AuditChain $chain): int
    {
        // Only the relay role can see across tenants, and only their ids. Deleted tenants are included.
        $tenantIds = $this->argument('tenant') === null
            ? DB::connection('pgsql_relay')->table('audit_entries')->distinct()->orderBy('tenant_id')->pluck('tenant_id')->all()
            : [$this->argument('tenant')];
        $exitCode = self::SUCCESS;

        foreach ($tenantIds as $tenantId) {
            $result = $context->run($tenantId, fn () => $chain->verify());

            if ($result->brokenAt === null) {
                // Cutting off the newest entries leaves a valid chain. Only a copy outside the database reveals it, so log it.
                $state = "{$tenantId}: {$result->length} entries, last hash {$result->lastHash}";
                $this->line($state);
                Log::info("Audit log of {$state}");

                continue;
            }

            $this->components->error("{$tenantId}: broken at entry {$result->brokenAt}");
            Log::critical('An audit log was changed.', ['tenant_id' => $tenantId, 'sequence' => $result->brokenAt]);
            $exitCode = self::FAILURE;
        }

        return $exitCode;
    }
}
