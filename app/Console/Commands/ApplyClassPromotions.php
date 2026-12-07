<?php

namespace App\Console\Commands;

use App\Services\ClassPromotion\PromoteClassService;
use Illuminate\Console\Command;

/** Promotions whose start date has come: close the old class (hourly). */
class ApplyClassPromotions extends Command
{
    protected $signature = 'classes:apply-promotions';

    protected $description = 'Finish class promotions whose start date has come';

    public function handle(PromoteClassService $service): int
    {
        $done = $service->applyDue();
        $this->info($done ? "Finished {$done} class promotion(s)." : 'No class promotion due.');

        return 0;
    }
}
