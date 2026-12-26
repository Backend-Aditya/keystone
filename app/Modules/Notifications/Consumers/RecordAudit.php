<?php

namespace App\Modules\Notifications\Consumers;

use App\Modules\Notifications\Audit\AuditChain;
use App\Modules\Notifications\Audit\AuditHash;
use App\Modules\Tenancy\Contracts\OutlivesTenant;
use App\Modules\Tenancy\Contracts\TenantEvent;

final readonly class RecordAudit implements OutlivesTenant
{
    public function __construct(private AuditChain $chain)
    {
        AuditHash::key();
    }

    public function handle(TenantEvent $event): void
    {
        $this->chain->append($event);
    }
}
