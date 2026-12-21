<?php

namespace App\Console\Commands;

use App\Refresh\RefreshDispatcher;
use Illuminate\Console\Command;

class ScheduleDue extends Command
{
    protected $signature = 'profiles:schedule';

    protected $description = 'Queue every profile that is due and not already pending';

    public function handle(RefreshDispatcher $dispatcher): int
    {
        $this->info("Queued {$dispatcher->scheduleDue()} profile(s).");

        return self::SUCCESS;
    }
}
