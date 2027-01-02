<?php

namespace App\Console\Commands;

use App\Support\SystemAlerts;
use Illuminate\Console\Command;

class CheckSystemAlerts extends Command
{
    protected $signature = 'alerts:check';
    protected $description = 'Raise or clear the alerts for a stopped order or lead sync';

    public function handle(): int
    {
        SystemAlerts::check();

        return self::SUCCESS;
    }
}
