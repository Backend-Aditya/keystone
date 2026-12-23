<?php

namespace App\Modules\Tenancy\Contracts;

interface TenantEventHandler
{
    /**
     * Apply the event. This runs inside the tenant of the event, in the transaction that marks the event as processed.
     *
     * Write only to the database. Anything else, such as an email, would be repeated when the transaction is retried.
     */
    public function handle(TenantEvent $event): void;
}
