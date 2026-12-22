<?php

namespace App\Console\Commands;

use App\Services\OutletPriceStoreDiscountScheduler;
use Illuminate\Console\Command;

class RunStoreDiscountSchedules extends Command
{
    protected $signature = 'outlet-price:run-store-discount-schedules';

    protected $description = 'Mulai dan akhiri jadwal Diskon Toko massal yang sudah jatuh tempo';

    public function handle(OutletPriceStoreDiscountScheduler $scheduler): int
    {
        $result = $scheduler->runDue();

        if ($result['ended'] || $result['started']) {
            $this->info("Jadwal diakhiri: {$result['ended']}, dimulai: {$result['started']}.");
        }

        return self::SUCCESS;
    }
}
