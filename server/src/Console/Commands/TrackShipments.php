<?php

namespace Fleetbase\Pallet\Console\Commands;

use Fleetbase\Pallet\Carriers\Carriers;
use Fleetbase\Pallet\Support\CarrierTracking;
use Illuminate\Console\Command;

/**
 * Every few minutes: asks carriers where the shipments they booked are. It asks about a few at a time, the longest
 * unasked first, for under a minute, and does nothing when no carrier extension is installed. A carrier that sends
 * updates itself is only asked now and then, as a net under its webhooks.
 */
class TrackShipments extends Command
{
    protected $signature   = 'pallet:track-shipments {--limit=40 : shipments to ask about in one run} {--seconds=45 : how long one run may take}';
    protected $description = 'Ask carriers where booked shipments are';

    public function handle()
    {
        if (!Carriers::any()) {
            return Command::SUCCESS;
        }
        $done = CarrierTracking::sweep(max(1, (int) $this->option('limit')), max(5, (int) $this->option('seconds')));
        $done['asked'] && $this->info("{$done['asked']} asked, {$done['changed']} moved, {$done['failed']} failed.");

        return Command::SUCCESS;
    }
}
