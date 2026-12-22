<?php

namespace Fleetbase\Pallet\Console\Commands;

use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Support\PurchaseClosing;
use Illuminate\Console\Command;

/** Nightly: closes purchase orders received in full some days ago, for companies that asked for it. */
class CloseReceivedOrders extends Command
{
    protected $signature   = 'pallet:close-received-orders';
    protected $description = 'Close received purchase orders with nothing left to settle, where a company asked for it';

    public function handle()
    {
        foreach (PurchaseOrder::query()->withoutGlobalScopes()->without(['supplier', 'warehouse', 'items'])->where('status', 'received')->whereNotNull('company_uuid')->distinct()->pluck('company_uuid') as $company) {
            try {
                ($done = PurchaseClosing::closeOld($company)) && $this->info("Closed {$done} orders.");
            } catch (\Throwable $failed) {
                report($failed);
                $this->error($failed->getMessage());
            }
        }

        return Command::SUCCESS;
    }
}
