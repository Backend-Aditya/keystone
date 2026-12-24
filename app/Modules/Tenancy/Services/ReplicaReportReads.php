<?php

namespace App\Modules\Tenancy\Services;

use App\Modules\Tenancy\Contracts\ReportReads;
use App\Modules\Tenancy\Contracts\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Row-level security applies on the replica as well, so its transaction needs the tenant too.
 *
 * PDO cannot limit how long it waits for an answer, only how long it takes to connect. So each report connects anew:
 * a connection kept from an earlier request could belong to a server that froze since.
 */
final readonly class ReplicaReportReads implements ReportReads
{
    private const string REPLICA = 'pgsql_replica';

    /** In a file, so that all workers of this server share it, also while Redis is down. */
    private const string IS_DOWN = 'replica-is-down';

    private const int SECONDS_TO_LEAVE_ALONE = 30;

    public function __construct(private TenantContext $context) {}

    public function run(Closure $read): mixed
    {
        $tenantId = $this->context->requireId();

        if (blank(config('database.connections.'.self::REPLICA.'.host')) || Cache::store('file')->has(self::IS_DOWN)) {
            return $read(DB::getDefaultConnection());
        }

        try {
            return DB::connection(self::REPLICA)->transaction(function (Connection $replica) use ($read, $tenantId): mixed {
                $replica->select("select set_config('app.tenant_id', ?, true), set_config('statement_timeout', '5s', true)", [$tenantId]);

                return $read(self::REPLICA);
            });
        } catch (PDOException $e) {
            // Down, too slow, or it cancelled the query to keep up with the primary. A mistake in the query fails again below.
            Cache::store('file')->put(self::IS_DOWN, true, self::SECONDS_TO_LEAVE_ALONE);
            report($e);
        } finally {
            DB::purge(self::REPLICA);
        }

        return $read(DB::getDefaultConnection());
    }
}
