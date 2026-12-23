<?php

namespace App\Modules\Tenancy\Contracts;

use Illuminate\Support\Facades\DB;

/**
 * Migration helper. Call it for every table that holds tenant data.
 */
final class RowLevelSecurity
{
    /**
     * Limit every read and write of the table to the active tenant, for the table owner as well.
     */
    public static function enable(string $table, string $tenantColumn = 'tenant_id'): void
    {
        // NULLIF: once a pooled connection has used SET LOCAL, the unset value reads as '' instead of null.
        $isCurrentTenant = "{$tenantColumn} = NULLIF(current_setting('app.tenant_id', true), '')::uuid";

        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement("CREATE POLICY tenant_isolation ON {$table} USING ({$isCurrentTenant}) WITH CHECK ({$isCurrentTenant})");
    }
}
