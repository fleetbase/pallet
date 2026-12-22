<?php

namespace Fleetbase\Pallet\Console\Commands;

use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\CountPlans;
use Fleetbase\Pallet\Support\Lots;
use Illuminate\Console\Command;

/**
 * Nightly: plans the counts a company's programme says are due, and takes lots that expired
 * out of use where their product asks for it. Both only for companies that turned them on.
 */
class PlanStockWork extends Command
{
    protected $signature   = 'pallet:plan-stock-work';
    protected $description = 'Plan due cycle counts and quarantine expired lots where a company asked for it';

    public function handle()
    {
        $was = session('company');
        foreach (Warehouse::query()->withoutGlobalScopes()->whereNotNull('company_uuid')->distinct()->pluck('company_uuid') as $company) {
            session(['company' => $company]);
            try {
                $made = CountPlans::generate()->count();
                $made && $this->info("Planned {$made} counts.");
                $this->expire($company);
            } catch (\Throwable $failed) {
                // one company's trouble does not keep the others from their counts
                report($failed);
                $this->error($failed->getMessage());
            }
        }
        session(['company' => $was]);

        return Command::SUCCESS;
    }

    private function expire(string $company): void
    {
        Batch::where('company_uuid', $company)->whereNotNull('expiry_date_at')->where('expiry_date_at', '<', now()->startOfDay())->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'released'))
            ->whereHas('product', fn ($query) => $query->where('on_expiry', 'quarantine'))->whereIn('uuid', Inventory::where('company_uuid', $company)->where('quantity', '>', 0)->whereNotNull('batch_uuid')->select('batch_uuid'))
            ->get()->each(fn ($batch) => Lots::status($batch, 'quarantine', 'Expired'));
    }
}
