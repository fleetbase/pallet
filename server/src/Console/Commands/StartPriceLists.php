<?php

namespace Fleetbase\Pallet\Console\Commands;

use Fleetbase\Pallet\Support\SupplierPrices;
use Illuminate\Console\Command;

/** Nightly: puts suppliers' price lists that start today in force, and lets go of the ones that ended. */
class StartPriceLists extends Command
{
    protected $signature   = 'pallet:start-price-lists';
    protected $description = 'Start and end suppliers’ price lists on their dates';

    public function handle()
    {
        ($changed = SupplierPrices::rollOver()) && $this->info("{$changed} prices changed.");

        return Command::SUCCESS;
    }
}
