<?php

namespace App\Modules\Notifications\Audit;

final readonly class AuditVerification
{
    /**
     * @param  int  $length  the number of entries that were checked and are intact
     * @param  int|null  $brokenAt  the sequence number of the first entry that does not fit, or null
     */
    public function __construct(public int $length, public string $lastHash, public ?int $brokenAt = null) {}
}
