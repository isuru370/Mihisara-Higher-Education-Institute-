<?php

namespace App\Console\Commands;

use App\Services\Offline\OfflinePaymentPack;
use Illuminate\Console\Command;

class BuildOfflinePaymentPack extends Command
{
    protected $signature = 'offline:payment-pack';

    protected $description = 'Build the offline copy of the payment screen (all active students, no phone numbers)';

    public function handle(OfflinePaymentPack $pack): int
    {
        $started = microtime(true);
        $meta = $pack->build();

        $this->info(sprintf(
            'Offline payment pack: %d students, %s KB, %.1fs.',
            $meta['students'],
            number_format(filesize($pack->path()) / 1024, 0),
            microtime(true) - $started
        ));

        return self::SUCCESS;
    }
}
