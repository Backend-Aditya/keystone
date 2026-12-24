<?php

namespace App\Modules\Tenancy\Contracts;

/**
 * How many API requests the active tenant made, in UTC. The numbers are up to a minute old.
 */
interface ApiUsage
{
    public function today(): int;

    public function thisMonth(): int;
}
