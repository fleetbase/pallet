<?php

namespace Fleetbase\Pallet\Providers;

use Fleetbase\FleetOps\Providers\FleetOpsServiceProvider;
use Fleetbase\Providers\CoreServiceProvider;

if (!class_exists(CoreServiceProvider::class)) {
    throw new \Exception('Pallet cannot be loaded without `fleetbase/core-api` installed!');
}

if (!class_exists(FleetOpsServiceProvider::class)) {
    throw new \Exception('Pallet cannot be loaded without `fleetbase/fleetops-api` installed!');
}

/**
 * Pallet WMS extension service provider.
 */
class PalletServiceProvider extends CoreServiceProvider
{
    /**
     * The observers registered with the service provider.
     *
     * @var array
     */
    public $observers = [];

    /**
     * The console commands registered with the service provider.
     *
     * @var array
     */
    public $commands = [
        \Fleetbase\Pallet\Console\Commands\ReleaseExpiredReservations::class,
        \Fleetbase\Pallet\Console\Commands\PlanStockWork::class,
        \Fleetbase\Pallet\Console\Commands\SeedStarterReports::class,
        \Fleetbase\Pallet\Console\Commands\CloseReceivedOrders::class,
        \Fleetbase\Pallet\Console\Commands\StartPriceLists::class,
        \Fleetbase\Pallet\Console\Commands\TrackShipments::class,
    ];

    /**
     * Register any application services.
     *
     * Within the register method, you should only bind things into the
     * service container. You should never attempt to register any event
     * listeners, routes, or any other piece of functionality within the
     * register method.
     *
     * More information on this can be found in the Laravel documentation:
     * https://laravel.com/docs/8.x/providers
     *
     * @return void
     */
    public function register()
    {
        $this->app->register(CoreServiceProvider::class);
        $this->app->register(FleetOpsServiceProvider::class);

        // Without this the report builder mounted on the analytics screen has no data
        // sources at all — its table list reads "No results found" and no report can be
        // built. FleetOps and the other extensions register the same way.
        $this->app->register(ReportSchemaServiceProvider::class);
    }

    /**
     * Bootstrap any package services.
     *
     * @return void
     *
     * @throws \Exception if the `fleetbase/core-api` package is not installed
     */
    public function boot()
    {
        \Fleetbase\Pallet\Support\PalletMailPreviews::register();
        $this->registerCommands();
        $this->scheduleCommands(function ($schedule) {
            // abandoned checkouts otherwise hold reserved stock forever
            $schedule->command('pallet:release-expired-reservations')->everyFiveMinutes()->storeOutputInDb();
            $schedule->command('pallet:plan-stock-work')->dailyAt('00:10')->storeOutputInDb();
            $schedule->command('pallet:close-received-orders')->dailyAt('00:20')->storeOutputInDb();
            $schedule->command('pallet:start-price-lists')->dailyAt('00:05')->storeOutputInDb();
            // asks carriers where booked shipments are: a few at a time, and nothing at all without a carrier extension
            $schedule->command('pallet:track-shipments')->everyFiveMinutes()->withoutOverlapping()->storeOutputInDb();
        });
        $this->registerObservers();
        // what a carrier says about a booking reaches the shipment it is for
        \Fleetbase\Carriers\Carriers::listen('pallet', fn (string $carrier, string $companyUuid, \Fleetbase\Carriers\Tracking $update) => \Fleetbase\Pallet\Support\CarrierTracking::push($carrier, $companyUuid, $update) !== null);
        \Fleetbase\Support\NotificationRegistry::register([
            \Fleetbase\Pallet\Notifications\TransferReceivedShort::class,
            \Fleetbase\Pallet\Notifications\CountAssigned::class,
            \Fleetbase\Pallet\Notifications\AdjustmentPending::class,
            \Fleetbase\Pallet\Notifications\ProductMention::class,
            \Fleetbase\Pallet\Notifications\WarehouseMention::class,
            \Fleetbase\Pallet\Notifications\PurchaseApprovalRequested::class,
            \Fleetbase\Pallet\Notifications\PurchaseDecided::class,
            \Fleetbase\Pallet\Notifications\PurchaseMention::class,
            \Fleetbase\Pallet\Notifications\ReceiptOverTolerance::class,
            \Fleetbase\Pallet\Notifications\SalesMention::class,
            \Fleetbase\Pallet\Notifications\SalesApprovalRequested::class,
            \Fleetbase\Pallet\Notifications\FulfilmentAsked::class,
        ]);
        // stock coming in goes to the sales order lines that wait for it, once it is really in
        // Model event listeners must not return false: Laravel then skips every listener after them,
        // including other packages' observers on the same model. Each listener below returns nothing.
        $serve = function (callable $give): void {
            \Illuminate\Support\Facades\DB::afterCommit(fn () => rescue($give));
        };
        \Fleetbase\Pallet\Models\Receipt::saved(function ($receipt) use ($serve): void {
            if ($receipt->status === 'posted' && ($receipt->wasChanged('status') || $receipt->wasRecentlyCreated)) {
                $serve(fn () => \Fleetbase\Pallet\Support\Backorders::received($receipt));
            }
        });
        \Fleetbase\Pallet\Models\StockTransfer::saved(function ($transfer) use ($serve): void {
            if ($transfer->wasChanged('status')) {
                $serve(fn () => \Fleetbase\Pallet\Support\Backorders::arrived($transfer));
            }
        });
        \Fleetbase\Pallet\Models\CycleCount::saved(function ($count) use ($serve): void {
            if ($count->wasChanged('status')) {
                $serve(fn () => \Fleetbase\Pallet\Support\Picking::counted($count));
            }
        });
        // a driver who collects or delivers a Pallet shipment in Fleet-Ops posts it here
        \Fleetbase\FleetOps\Models\Order::updated(function ($order) use ($serve): void {
            if ($order->wasChanged('started') || $order->wasChanged('status')) {
                $serve(fn () => \Fleetbase\Pallet\Support\Delivery::changed($order));
            }
        });
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
    }
}
