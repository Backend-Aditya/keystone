<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Events\OutboxRelay;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('events:prune')]
#[Description('Delete old events')]
class PruneEvents extends Command
{
    private const int KEEP_PUBLISHED_DAYS = 7;

    /** Must exceed Kafka's retention, 7 days by default: an event that is delivered again must still be recognised. */
    private const int KEEP_PROCESSED_DAYS = 30;

    /**
     * Execute the console command.
     */
    public function handle(OutboxRelay $relay): int
    {
        $this->components->info("Deleted {$relay->prune(self::KEEP_PUBLISHED_DAYS)} published events.");
        $this->components->info("Forgot {$relay->pruneProcessed(self::KEEP_PROCESSED_DAYS)} processed events.");

        return self::SUCCESS;
    }
}
