<?php

namespace App\Console\Commands;

use App\Support\ProvinceRts;
use Illuminate\Console\Command;

class RefreshRtsHeatmap extends Command
{
    protected $signature = 'rts:refresh-heatmap';

    protected $description = 'Work out the RTS Heatmap numbers ahead of time';

    public function handle(): int
    {
        $data = ProvinceRts::refresh();
        $this->info(count($data['cells']) . ' cells, ' . $data['unchecked'] . ' finished orders without a checked province.');

        return self::SUCCESS;
    }
}
