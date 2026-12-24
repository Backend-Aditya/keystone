<?php

namespace App\Modules\Tenancy\Services;

use App\Modules\Tenancy\Contracts\ReportReads;
use App\Modules\Tenancy\Contracts\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Row-level security applies on the replica as well, so its transaction needs the tenant too.
 */
final readonly class ReplicaReportReads implements ReportReads
{
    private const string REPLICA = 'pgsql_replica';

    public function __construct(private TenantContext $context) {}

    public function run(Closure $read): mixed
    {
        $tenantId = $this->context->requireId();

        if (blank(config('database.connections.'.self::REPLICA.'.host'))) {
            return $read(DB::getDefaultConnection());
        }

        try {
            return DB::connection(self::REPLICA)->transaction(function (Connection $replica) use ($read, $tenantId): mixed {
                $replica->select("select set_config('app.tenant_id', ?, true)", [$tenantId]);

                return $read(self::REPLICA);
            });
        } catch (PDOException $e) {
            // Down, or it cancelled the query to keep up with the primary. A mistake in the query fails again below.
            report($e);

            return $read(DB::getDefaultConnection());
        }
    }
}
