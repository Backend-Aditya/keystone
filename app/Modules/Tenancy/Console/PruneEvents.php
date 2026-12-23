<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Events\OutboxRelay;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('events:prune')]
#[Description('Delete old published events')]
class PruneEvents extends Command
{
    private const int KEEP_PUBLISHED_DAYS = 7;

    /**
     * Execute the console command.
     */
    public function handle(OutboxRelay $relay): int
    {
        $this->components->info("Deleted {$relay->prune(self::KEEP_PUBLISHED_DAYS)} published events.");

        return self::SUCCESS;
    }
}
