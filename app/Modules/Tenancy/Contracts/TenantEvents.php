<?php

namespace App\Modules\Tenancy\Contracts;

use App\Modules\Identity\Contracts\Principal;
use LogicException;

interface TenantEvents
{
    /**
     * Save an event in the current transaction, to be published once that transaction commits.
     *
     * Call it after the write it describes: the lock on the changed row then keeps the events of one record in order.
     * Never pass secrets or email addresses, because every consumer can read the data.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws LogicException when no tenant is active
     */
    public function record(TenantEventType $type, string $subjectId, array $data, Principal $actor): void;
}
