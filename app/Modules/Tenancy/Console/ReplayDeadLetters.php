<?php

namespace App\Modules\Tenancy\Console;

use App\Modules\Tenancy\Events\DeadLetterReplay;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('events:replay-dead-letters')]
#[Description('Send events that failed through Kafka again, after fixing the cause')]
class ReplayDeadLetters extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DeadLetterReplay $replay): int
    {
        $count = $replay->run();
        $this->components->info("Replayed {$count} ".Str::plural('event', $count).'.');

        return self::SUCCESS;
    }
}
