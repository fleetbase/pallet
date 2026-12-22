<?php

use Fleetbase\Pallet\Console\Commands\PlanStockWork;
use Fleetbase\Pallet\Http\Controllers\CountController;
use Fleetbase\Pallet\Http\Controllers\HoldController;
use Fleetbase\Pallet\Http\Controllers\LotController;
use Fleetbase\Pallet\Http\Controllers\TransferController;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\StockTransferItem;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\CountPlans;
use Fleetbase\Pallet\Support\Counts;
use Fleetbase\Pallet\Support\Holds;
use Fleetbase\Pallet\Support\Lots;
use Fleetbase\Pallet\Support\Transfers;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/*
 * Stock on its way or held back: transfers from draft to settled, blind counts with a
 * recount, lots held, inspected and traced, and holds that expire, go stale or are picked.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->place   = fn (string $name) => Warehouse::create(['company_uuid' => $this->company, 'name' => $name, 'code' => 'W' . Str::random(6), 'status' => 'active', 'type' => 'standard']);
    $this->from    = ($this->place)('North');
    $this->to      = ($this->place)('South');
    $this->bin     = fn (string $code, $warehouse = null, array $more = []) => BinLocation::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => ($warehouse ?? $this->from)->uuid, 'bin_number' => $code, 'type' => 'pick', 'status' => 'active', 'is_pickable' => true, 'capacity' => 1000]);
    $this->item    = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Bracket', 'sku' => 'S-' . Str::random(8), 'unit_cost' => 200]);
    $this->stock   = fn (Product $product, int $units, array $more = []) => Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->from->uuid, 'quantity' => $units, 'status' => 'active']);
    $this->draft   = fn (array $lines) => Transfers::save(null, ['from' => $this->from, 'to' => $this->to, 'type' => 'standard', 'lines' => $lines]);
    $this->sent    = function (array $lines) {
        $transfer = Transfers::submit(($this->draft)($lines));

        return Transfers::ship($transfer->status === 'pending' ? Transfers::approve($transfer) : $transfer);
    };
    $this->onHand  = fn (Product $product, $warehouse) => (int) Inventory::where('product_uuid', $product->uuid)->where('warehouse_uuid', $warehouse->uuid)->sum('quantity');
});

function controlAsk(array $input = []): Request
{
    $request = Request::create('/', 'POST', $input);
    $request->setLaravelSession(app('session.store'));

    return $request;
}

function controlSaid($response): array
{
    return $response->getData(true);
}

/* ── Transfers ────────────────────────────────────────────────────────── */

test('approving a transfer sets the units aside and moves nothing', function () {
    $product     = ($this->item)();
    $row         = ($this->stock)($product, 20);
    $this->draft = ($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 8]]);
    $transfer    = Transfers::submit($this->draft);
    expect($transfer->status)->toBe('pending');

    Transfers::approve($transfer);
    $row->refresh();
    expect($row->quantity)->toBe(20)->and($row->reserved_quantity)->toBe(8)->and($row->available_quantity)->toBe(12);
    $hold = InventoryReservation::where('stock_transfer_uuid', $transfer->uuid)->first();
    expect($hold->type)->toBe('hard')->and($hold->expires_at)->toBeNull()->and($hold->number)->toBe('RES-0001')->and(Holds::owned($hold))->toContain($transfer->transfer_number);
});

test('a transfer under the limit of its warehouse needs no approval, one over it does', function () {
    Warehouses::saveSettings($this->from, 'access', ['approvals' => ['transfer' => ['over' => 1000]]]);
    $product = ($this->item)();
    ($this->stock)($product, 50);

    expect(Transfers::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 5]]))->status)->toBe('approved')
        ->and(Transfers::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 6]]))->status)->toBe('pending');
});

test('more than is free is refused by line, and a soft hold makes room while a hard one does not', function () {
    $product = ($this->item)();
    ($this->stock)($product, 10);
    Holds::hold(['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->from->uuid, 'quantity' => 4, 'type' => 'hard']);
    $soft = Holds::hold(['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->from->uuid, 'quantity' => 4, 'type' => 'soft'])[0];

    $said = Transfers::preview(['from' => $this->from, 'to' => $this->to, 'type' => 'standard', 'lines' => [['product_uuid' => $product->uuid, 'quantity' => 7]]]);
    expect($said['issues'])->toBe(1)->and($said['lines'][0]['error']['free'])->toBe(6);
    expect(fn () => Transfers::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 7]])))->toThrow(RuntimeException::class, 'Line 1');

    $transfer = Transfers::approve(Transfers::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 5]])));
    $soft->refresh();
    expect($soft->quantity + 0)->toBe(1)->and(Inventory::where('product_uuid', $product->uuid)->first()->reserved_quantity)->toBe(10);
});

test('picking short ships what was picked and frees the rest', function () {
    $product  = ($this->item)();
    $row      = ($this->stock)($product, 20);
    $transfer = Transfers::approve(Transfers::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 10]])));
    Transfers::pick($transfer, [['uuid' => $transfer->items->first()->uuid, 'picked' => 7]]);
    $transfer = Transfers::ship($transfer, ['carrier' => 'Own fleet']);

    $row->refresh();
    expect($transfer->status)->toBe('in_transit')->and($row->quantity)->toBe(13)->and($row->reserved_quantity)->toBe(0)->and($row->available_quantity)->toBe(13)
        ->and($transfer->items()->first()->shipped())->toBe(7)
        ->and(Transfers::outstanding($transfer->items()->first()))->toBe(7);
});

test('shipping by the older route works on a transfer whose units are set aside', function () {
    $product  = ($this->item)();
    $row      = ($this->stock)($product, 10);
    $transfer = Transfers::approve(Transfers::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 4]])));
    $transfer->fresh()->ship();
    expect($row->refresh()->quantity)->toBe(6)->and($row->reserved_quantity)->toBe(0);
    $transfer->fresh()->cancel(true);
    expect(($this->onHand)($product, $this->from))->toBe(10);
});

test('cancelling an approved transfer frees its units', function () {
    $product  = ($this->item)();
    $row      = ($this->stock)($product, 10);
    $transfer = Transfers::approve(Transfers::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 4]])));
    controlSaid((new TransferController())->cancel(controlAsk(['reason' => 'No longer needed']), $transfer->public_id));
    expect($row->refresh()->available_quantity)->toBe(10)->and($transfer->fresh()->status)->toBe('cancelled');
});

test('receiving keeps lots, sets damaged units apart and leaves the differences open', function () {
    $product  = ($this->item)(['name' => 'Bolt']);
    $batch    = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'batch_number' => 'L-1', 'quantity' => 20]);
    ($this->stock)($product, 20, ['batch_uuid' => $batch->uuid, 'lot_number' => 'L-1']);
    $other    = ($this->item)(['name' => 'Panel']);
    ($this->stock)($other, 5);
    $bin              = ($this->bin)('A-01-01', $this->to);
    $transfer         = ($this->sent)([['product_uuid' => $product->uuid, 'quantity' => 12], ['product_uuid' => $other->uuid, 'quantity' => 3]]);
    [$first, $second] = $transfer->items()->orderBy('id')->get()->all();

    $transfer = Transfers::receive($transfer, ['lines' => [['uuid' => $first->uuid, 'received' => 10, 'damaged' => 2, 'to' => $bin->uuid], ['uuid' => $second->uuid, 'received' => 4]]]);
    expect($transfer->status)->toBe('discrepancy');
    $good = Inventory::where('warehouse_uuid', $this->to->uuid)->where('product_uuid', $product->uuid)->where('status', 'active')->first();
    $bad  = Inventory::where('warehouse_uuid', $this->to->uuid)->where('product_uuid', $product->uuid)->where('status', 'quarantined')->first();
    expect($good->quantity)->toBe(8)->and($good->lot_number)->toBe('L-1')->and($good->bin_location_uuid)->toBe($bin->uuid)->and($bad->quantity)->toBe(2)->and($bad->batch_uuid)->toBe($batch->uuid);
    expect(collect(Transfers::differences($transfer->fresh()))->pluck('quantity', 'kind')->all())->toBe(['short' => 2, 'damaged' => 2, 'over' => 1]);
});

test('every difference needs an answer, and the answers post what the preview said', function () {
    $product  = ($this->item)();
    ($this->stock)($product, 20);
    $transfer = ($this->sent)([['product_uuid' => $product->uuid, 'quantity' => 10]]);
    $item     = $transfer->items()->first();
    $transfer = Transfers::receive($transfer, ['lines' => [['uuid' => $item->uuid, 'received' => 9, 'damaged' => 1]]]);
    expect(fn () => Transfers::resolve($transfer, ["{$item->uuid}:short" => ['answer' => 'loss']]))->toThrow(RuntimeException::class, 'every difference');

    $answers = ["{$item->uuid}:short" => ['answer' => 'loss'], "{$item->uuid}:damaged" => ['answer' => 'write_off']];
    $writes  = controlSaid((new TransferController())->resolve(controlAsk(['dry_run' => true, 'answers' => $answers]), $transfer->public_id));
    expect($writes['value'])->toEqual(-400)->and($writes['after']['state'])->toBe('completed')->and($writes['after']['in_transit'])->toBe(0);

    $transfer = Transfers::resolve($transfer, $answers, 'Pallet split open');
    expect($transfer->status)->toBe('completed')->and(($this->onHand)($product, $this->to))->toBe(8)->and(($this->onHand)($product, $this->from))->toBe(10)
        ->and(StockAdjustment::where('product_uuid', $product->uuid)->sum('quantity') + 0)->toBe(-2);
    // the loss is in no warehouse, so it is in no warehouse's ledger
    expect(StockTransaction::where('product_uuid', $product->uuid)->where('destination_uuid', $this->to->uuid)->sum('quantity') + 0)->toBe(8);
});

test('units that never left go back on their row, and ones kept in transit can still arrive', function () {
    $product  = ($this->item)();
    $row      = ($this->stock)($product, 20);
    $transfer = ($this->sent)([['product_uuid' => $product->uuid, 'quantity' => 10]]);
    $item     = $transfer->items()->first();
    $transfer = Transfers::receive($transfer, ['lines' => [['uuid' => $item->uuid, 'received' => 6]]]);
    $transfer = Transfers::resolve($transfer, ["{$item->uuid}:short" => ['answer' => 'open']]);
    expect($transfer->status)->toBe('discrepancy');
    $transfer = Transfers::receive($transfer, ['lines' => [['uuid' => $item->uuid, 'received' => 3]]]);
    $transfer = Transfers::resolve($transfer, ["{$item->uuid}:short" => ['answer' => 'return']]);
    expect($transfer->status)->toBe('completed')->and($row->refresh()->quantity)->toBe(11)->and(($this->onHand)($product, $this->to))->toBe(9);
});

test('receiving more than was sent corrects the source or opens a transfer back', function () {
    $product  = ($this->item)();
    $row      = ($this->stock)($product, 20);
    $transfer = ($this->sent)([['product_uuid' => $product->uuid, 'quantity' => 10]]);
    $item     = $transfer->items()->first();
    $transfer = Transfers::receive($transfer, ['lines' => [['uuid' => $item->uuid, 'received' => 12]]]);
    expect(($this->onHand)($product, $this->to))->toBe(12);
    $transfer = Transfers::resolve($transfer, ["{$item->uuid}:over" => ['answer' => 'correct']]);
    expect($row->refresh()->quantity)->toBe(8)->and($transfer->status)->toBe('completed');

    $second = ($this->sent)([['product_uuid' => $product->uuid, 'quantity' => 2]]);
    $item   = $second->items()->first();
    $second = Transfers::resolve(Transfers::receive($second, ['lines' => [['uuid' => $item->uuid, 'received' => 3]]]), ["{$item->uuid}:over" => ['answer' => 'back']]);
    $back   = StockTransfer::where('return_of_uuid', $second->uuid)->first();
    expect($back->status)->toBe('draft')->and($back->items->first()->quantity)->toBe(1);
});

test('an old transfer that received nothing is a discrepancy, and linking its adjustment moves no stock', function () {
    $product  = ($this->item)();
    $old      = StockTransfer::create(['company_uuid' => $this->company, 'from_warehouse_uuid' => $this->from->uuid, 'to_warehouse_uuid' => $this->to->uuid, 'type' => 'standard', 'status' => 'completed', 'shipped_at' => now()->subDays(3), 'received_at' => now()->subDays(3)]);
    $item     = StockTransferItem::create(['company_uuid' => $this->company, 'stock_transfer_uuid' => $old->uuid, 'product_uuid' => $product->uuid, 'quantity' => 10, 'quantity_received' => 0]);
    $row      = ($this->stock)($product, 10, ['warehouse_uuid' => $this->to->uuid]);
    $fix      = StockAdjustment::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $this->to->uuid, 'type' => 'add', 'reason' => "Transfer {$old->transfer_number} in", 'quantity' => 10, 'before_quantity' => 0, 'after_quantity' => 10, 'status' => 'posted']);

    $old = $old->fresh();
    expect(Transfers::state($old))->toBe('discrepancy');
    $counts = controlSaid((new TransferController())->counts(controlAsk()));
    expect($counts['views']['discrepancy'])->toBe(1)->and($counts['views']['completed'])->toBe(0)->and($counts['unexplained']['nothing'])->toBe(1);
    $document = controlSaid((new TransferController())->show($old->public_id));
    expect($document['open'][0]['likely'][0]['uuid'])->toBe($fix->uuid)->and($document['open'][0]['likely'][0]['names_it'])->toBeTrue();

    $done = Transfers::resolve($old, ["{$item->uuid}:old" => ['answer' => 'link', 'adjustment' => $fix->uuid]]);
    expect($row->refresh()->quantity)->toBe(10)->and($item->refresh()->quantity_received)->toBe(10)->and(Transfers::state($done->fresh()))->toBe('completed');
});

test('the transfer document and its ledger answer at every step', function () {
    $product  = ($this->item)();
    ($this->stock)($product, 20);
    $transfer = ($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 10]]);
    $asked    = new TransferController();
    expect(controlSaid($asked->show($transfer->public_id))['plan']['units'])->toBe(10);
    controlSaid($asked->submit($transfer->public_id));
    controlSaid($asked->approve($transfer->public_id));
    expect(controlSaid($asked->show($transfer->public_id))['holds'][0]['quantity'])->toBe(10);
    controlSaid($asked->ship(controlAsk(['carrier' => 'Own fleet']), $transfer->public_id));
    expect(controlSaid($asked->receiving($transfer->public_id))['lines'])->toHaveKey($transfer->items->first()->uuid);
    $kept = controlSaid($asked->receive(controlAsk(['keep' => true, 'lines' => [['uuid' => $transfer->items->first()->uuid, 'received' => 4]]]), $transfer->public_id));
    expect($kept['state'])->toBe('in_transit')->and($kept['receipt']['lines'][0]['received'])->toBe(4);
    $done = controlSaid($asked->receive(controlAsk(['lines' => [['uuid' => $transfer->items->first()->uuid, 'received' => 10]]]), $transfer->public_id));
    expect($done['state'])->toBe('completed');
    $ledger = collect(controlSaid($asked->ledger($transfer->public_id))['rows']);
    expect($ledger->where('type', 'transferred')->pluck('quantity')->all())->toBe([-10, 10]);
    expect(controlSaid($asked->index(controlAsk(['view' => 'completed'])))['data'][0]['received'])->toBe(10);
});

/* ── Counts ───────────────────────────────────────────────────────────── */

test('a blind count sends no expected figure until it is revealed with a reason', function () {
    $product = ($this->item)();
    $bin     = ($this->bin)('B-01-01');
    $empty   = ($this->bin)('B-01-02');
    ($this->stock)($product, 12, ['bin_location_uuid' => $bin->uuid]);
    $count   = Counts::plan($this->from, ['kind' => 'locations', 'locations' => [$bin->uuid, $empty->uuid]], []);
    expect($count->items)->toHaveCount(2);
    $asked   = new CountController();
    $screen  = controlSaid($asked->start($count->public_id));
    expect(json_encode($screen))->not->toContain('"expected":12')->and(json_encode(controlSaid($asked->show($count->public_id))))->not->toContain('"expected":12');
    expect($bin->refresh()->stops_picking)->toBeTruthy();
    $seen = controlSaid($asked->reveal(controlAsk(['location' => $bin->uuid, 'reason' => 'Label torn']), $count->public_id));
    expect($seen['locations'][0]['items'][0]['expected'])->toBe(12)->and($count->fresh()->meta['reveals'][0]['reason'])->toBe('Label torn');
});

test('lines too far off go to a recount, then posting corrects stock and makes rows for what was found', function () {
    $product = ($this->item)();
    $found   = ($this->item)(['name' => 'Panel']);
    $bins    = [($this->bin)('B-01-01'), ($this->bin)('B-01-02'), ($this->bin)('B-01-03')];
    $first   = ($this->stock)($product, 100, ['bin_location_uuid' => $bins[0]->uuid]);
    $second  = ($this->stock)($product, 12, ['bin_location_uuid' => $bins[1]->uuid]);
    $count   = Counts::start(Counts::plan($this->from, ['kind' => 'all'], ['units' => 0, 'percent' => 0]));
    $line    = fn ($row) => $count->items()->where('inventory_uuid', $row->uuid)->first()->uuid;

    expect(fn () => Counts::record($count, $bins[0]->uuid, []))->toThrow(RuntimeException::class, 'every item');
    Counts::record($count, $bins[0]->uuid, [['item' => $line($first), 'quantity' => 100]]);
    Counts::record($count, $bins[1]->uuid, [['item' => $line($second), 'quantity' => 11]]);
    $count = Counts::record($count, $bins[2]->uuid, [['product' => $found->uuid, 'quantity' => 3]]);
    expect($count->stage)->toBe('recount_pending')->and(Counts::state($count))->toBe('recount')->and($bins[0]->refresh()->blocked_at)->toBeNull()->and($bins[1]->refresh()->blocked_at)->not->toBeNull();

    $count = Counts::recount($count, []);
    $count = Counts::record($count, $bins[1]->uuid, [['item' => $line($second), 'quantity' => 11]]);
    $extra = $count->items()->where('is_found', true)->first();
    $count = Counts::record($count, $bins[2]->uuid, [['item' => $extra->uuid, 'quantity' => 3]]);
    expect($count->status)->toBe('completed');
    $document = controlSaid((new CountController())->show($count->public_id));
    expect($document['figures']['net'])->toEqual(400)->and($document['writes'])->toHaveCount(2)->and($document['accuracy'])->toEqual(50);

    $second->refresh()->update(['quantity' => 15, 'available_quantity' => 15]);
    $count = Counts::post($count);
    expect($second->refresh()->quantity)->toBe(14)->and(Inventory::where('product_uuid', $found->uuid)->where('bin_location_uuid', $bins[2]->uuid)->first()->quantity)->toBe(3)->and($bins[1]->refresh()->blocked_at)->toBeNull()
        ->and(StockAdjustment::where('reference', $count->count_number)->count())->toBe(2)->and($count->posted_at)->not->toBeNull();
    $report = controlSaid((new CountController())->variance(controlAsk()));
    expect($report['counts'])->toBe(1)->and($report['variances'])->toBe(2)->and($report['recount_rate'])->toEqual(50);
});

test('the older routes go through the same rules for a count planned here', function () {
    $product = ($this->item)();
    $row     = ($this->stock)($product, 10);
    $count   = Counts::plan($this->from, ['kind' => 'all'], ['recounts' => 0]);
    $count->start();
    Counts::record($count->fresh(), null, [['item' => $count->items()->first()->uuid, 'quantity' => 9]]);
    $count->fresh()->approve();
    expect($row->refresh()->quantity)->toBe(9);
});

test('rejecting a count leaves stock alone and opens its locations', function () {
    $product = ($this->item)();
    $bin     = ($this->bin)('B-01-01');
    $row     = ($this->stock)($product, 10, ['bin_location_uuid' => $bin->uuid]);
    $count   = Counts::start(Counts::plan($this->from, ['kind' => 'all'], []));
    expect(fn () => Counts::reject($count, ''))->toThrow(RuntimeException::class, 'Say why');
    Counts::reject($count, 'Wrong zone');
    expect($row->refresh()->quantity)->toBe(10)->and($bin->refresh()->blocked_at)->toBeNull()->and($count->fresh()->status)->toBe('rejected');
});

test('the programme plans what is due once, only when it is on', function () {
    $product = ($this->item)();
    $row     = ($this->stock)($product, 10);
    $row->forceFill(['last_counted_at' => now()->subDays(40)])->save();
    $asked   = new CountController();
    $this->artisan('pallet:plan-stock-work');
    expect(CycleCount::where('company_uuid', $this->company)->count())->toBe(0);
    $set = controlSaid($asked->saveProgramme(controlAsk(['on' => true, 'classes' => ['A' => 30, 'B' => 60, 'C' => 90], 'lead_days' => 1])));
    expect($set['on'])->toBeTrue()->and($set['classes'][0]['overdue'])->toBe(1);
    expect(CountPlans::generate())->toHaveCount(1)->and(CountPlans::generate())->toHaveCount(0);
    expect(PlanStockWork::class)->toBeString();
});

/* ── Lots ─────────────────────────────────────────────────────────────── */

test('holding a lot takes it out of available everywhere, and releasing gives back only that', function () {
    $product = ($this->item)();
    $batch   = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'batch_number' => 'L-9', 'quantity' => 30]);
    $of      = ['batch_uuid' => $batch->uuid, 'lot_number' => 'L-9'];
    $good    = ($this->stock)($product, 20, $of);
    $bad     = ($this->stock)($product, 5, $of + ['status' => 'quarantined']);
    $loose   = ($this->stock)($product, 5, ['warehouse_uuid' => $this->to->uuid]);
    expect(fn () => Lots::status($batch, 'hold', null))->toThrow(RuntimeException::class);
    Lots::status($batch, 'recalled', 'Supplier notice', [$loose->uuid]);
    expect($good->refresh()->status)->toBe('quarantined')->and($loose->refresh()->status)->toBe('quarantined')->and(Holds::rows($product->uuid, null, $this->from->uuid))->toHaveCount(0);
    Lots::status($batch, 'released', null);
    expect($good->refresh()->status)->toBe('active')->and($loose->refresh()->status)->toBe('active')->and($bad->refresh()->status)->toBe('quarantined');
});

test('a product’s own rules decide which lot goes first and what is too old to ship', function () {
    $product = ($this->item)(['min_ship_days' => 7]);
    foreach (['A' => 3, 'B' => 40, 'C' => 20] as $lot => $days) {
        $batch = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'batch_number' => $lot, 'quantity' => 10, 'expiry_date_at' => now()->addDays($days)]);
        ($this->stock)($product, 10, ['batch_uuid' => $batch->uuid, 'lot_number' => $lot, 'expiry_date_at' => now()->addDays($days), 'received_at' => now()->subDays($days)]);
    }
    $next = Lots::nextAllocation($product, $this->from->uuid, 15);
    expect($next['lines']->pluck('take', 'lot')->all())->toBe(['C' => 10, 'B' => 5, 'A' => 0])->and($next['lines'][2]['why'])->toBe('short');
    $said = controlSaid((new LotController())->expiryRules(controlAsk(['pick_order' => 'fifo', 'min_ship_days' => 0, 'expiry_warn_days' => 10, 'on_expiry' => 'block']), $product->public_id));
    expect($said['allocation']['lines'][0]['lot'])->toBe('B')->and($said['lots'][0]['shelf']['state'])->toBe('soon');
});

test('an expired lot is not picked unless its product says it may still ship', function () {
    $product = ($this->item)();
    foreach (['OLD' => -2, 'NEW' => 40] as $lot => $days) {
        $batch = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'batch_number' => $lot, 'quantity' => 10, 'expiry_date_at' => now()->addDays($days)]);
        ($this->stock)($product, 10, ['batch_uuid' => $batch->uuid, 'lot_number' => $lot, 'expiry_date_at' => now()->addDays($days), 'received_at' => now()->subDays(50 - $days)]);
    }
    $next = Lots::nextAllocation($product, $this->from->uuid, 15);
    expect(Lots::onExpiry($product))->toBe('block')->and($next['short'])->toBe(5)->and($next['lines']->pluck('take', 'lot')->all())->toBe(['NEW' => 10, 'OLD' => 0])->and($next['lines'][1]['why'])->toBe('expired');
    $said = controlSaid((new LotController())->expiryRules(controlAsk(['on_expiry' => 'allow', 'quantity' => 15]), $product->public_id));
    expect($said['rules']['on_expiry'])->toBe('allow')->and($said['allocation']['short'])->toBe(0)->and(collect($said['allocation']['lines'])->pluck('take', 'lot')->all())->toBe(['OLD' => 10, 'NEW' => 5]);
});

test('an inspection releases part, keeps the rest for its supplier, and pairs the movements', function () {
    $product = ($this->item)();
    $batch   = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'batch_number' => 'Q-1', 'quantity' => 50, 'status' => 'quarantine']);
    $bin     = ($this->bin)('B-01-01');
    $row     = ($this->stock)($product, 50, ['batch_uuid' => $batch->uuid, 'lot_number' => 'Q-1', 'status' => 'quarantined']);
    $asked   = new LotController();
    expect(controlSaid($asked->quality(controlAsk()))['data'][0]['quantity'])->toBe(50);
    $with    = ['checks' => [['name' => 'No rust', 'result' => 'fail']], 'sample' => 20, 'failed' => 2, 'decision' => 'partial', 'released' => 48, 'release_to' => $bin->uuid, 'reject_to' => 'return'];
    $plan    = controlSaid($asked->inspect(controlAsk($with + ['dry_run' => true]), $row->uuid));
    expect($plan['reject'])->toBe(2)->and($plan['refusal'])->toBeNull()->and($plan['writes'])->toHaveCount(3);
    controlSaid($asked->inspect(controlAsk($with), $row->uuid));
    expect($row->refresh()->quantity)->toBe(50);
    controlSaid($asked->inspect(controlAsk($with + ['post' => true]), $row->uuid));
    expect($batch->refresh()->status)->toBe('released');
    expect($row->refresh()->quantity)->toBe(2)->and($row->status)->toBe('quarantined')->and(Inventory::where('bin_location_uuid', $bin->uuid)->first()->quantity)->toBe(48);
    $moves = StockTransaction::where('product_uuid', $product->uuid)->where('transaction_type', 'moved')->get();
    expect($moves->sum('quantity'))->toBe(0)->and($moves->pluck('pair_uuid')->unique())->toHaveCount(1);
    expect(controlSaid($asked->inspection($row->uuid))['template']['checks'][0]['name'])->toBe('No rust');
});

test('units of a stock row can be put in quality control, but not the reserved ones', function () {
    $product = ($this->item)();
    $row     = ($this->stock)($product, 10);
    Holds::hold(['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->from->uuid, 'quantity' => 4, 'type' => 'hard']);
    $asked   = new LotController();
    expect($asked->quarantine(controlAsk(['quantity' => 7, 'reason' => 'Wet box']), $row->uuid)->getStatusCode())->not->toBe(200);
    expect($asked->quarantine(controlAsk(['quantity' => 6]), $row->uuid)->getStatusCode())->not->toBe(200);
    $held = controlSaid($asked->quarantine(controlAsk(['quantity' => 6, 'reason' => 'Wet box']), $row->uuid));
    expect($held['quantity'])->toBe(6)->and($row->refresh()->quantity)->toBe(4)->and($row->available_quantity)->toBe(0)->and(($this->onHand)($product, $this->from))->toBe(10);
    expect(StockTransaction::where('product_uuid', $product->uuid)->where('transaction_type', 'moved')->sum('quantity') + 0)->toBe(0);
});

test('a trace follows a lot through transfers to the units that lost it, which can be tagged again', function () {
    $product = ($this->item)();
    $batch   = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'batch_number' => 'T-1', 'quantity' => 20]);
    $row     = ($this->stock)($product, 20, ['batch_uuid' => $batch->uuid, 'lot_number' => 'T-1']);
    $old     = StockTransfer::create(['company_uuid' => $this->company, 'from_warehouse_uuid' => $this->from->uuid, 'to_warehouse_uuid' => $this->to->uuid, 'type' => 'standard', 'status' => 'completed', 'shipped_at' => now()]);
    StockTransferItem::create(['company_uuid' => $this->company, 'stock_transfer_uuid' => $old->uuid, 'product_uuid' => $product->uuid, 'quantity' => 6, 'quantity_received' => 6]);
    $row->deduct(6, 'transferred', $old->movementReference($old->items()->first()));
    $loose   = ($this->stock)($product, 6, ['warehouse_uuid' => $this->to->uuid]);

    $asked = new LotController();
    $trace = controlSaid($asked->trace($batch->public_id))['trace'];
    expect($trace['untagged'][0]['units'])->toBe(6)->and($trace['transfers'][0]['to'])->toBe('South')->and($trace['figures']['transferred']['units'])->toBe(6);
    $after = controlSaid($asked->retag(controlAsk(['rows' => [$loose->uuid]]), $batch->public_id));
    expect($after['untagged'])->toBe([])->and($after['on_hand'])->toBe(20);
    $made = controlSaid($asked->split(controlAsk(['row' => $row->uuid, 'quantity' => 4, 'batch_number' => 'T-1B']), $batch->public_id));
    expect(controlSaid($asked->trace($batch->public_id))['trace']['relatives'][0]['number'])->toBe('T-1B')->and(controlSaid($asked->trace($made['public_id']))['trace']['relatives'][0]['is_parent'])->toBeTrue();
    expect($made['on_hand'])->toBe(4)->and($made['number'])->toBe('T-1B')->and(($this->onHand)($product, $this->from))->toBe(14);
    expect(controlSaid($asked->movements(controlAsk(), $batch->public_id))['total'])->toBeGreaterThan(2);
});

/* ── Reservations ─────────────────────────────────────────────────────── */

test('a hold larger than one row makes one reservation per row, and more than is free is refused', function () {
    $product = ($this->item)();
    ($this->stock)($product, 6);
    ($this->stock)($product, 6);
    $asked = new HoldController();
    $seen  = controlSaid($asked->preview(controlAsk(['product' => $product->uuid, 'warehouse' => $this->from->uuid, 'quantity' => 9])));
    expect($seen['fits'])->toBeTrue()->and($seen['available'])->toBe(12);
    $made = controlSaid($asked->store(controlAsk(['product' => $product->uuid, 'warehouse' => $this->from->uuid, 'quantity' => 9, 'type' => 'soft', 'expires_at' => now()->addDay()->toIso8601String()])))['holds'];
    expect(array_column($made, 'quantity'))->toBe([6, 3])->and($made[1]['number'])->toBe('RES-0002')->and($made[0]['state'])->toBe('expiring');
    expect($asked->store(controlAsk(['product' => $product->uuid, 'warehouse' => $this->from->uuid, 'quantity' => 4, 'type' => 'soft']))->getStatusCode())->not->toBe(200);
    // a hard hold takes from the newest soft one first
    controlSaid($asked->store(controlAsk(['product' => $product->uuid, 'warehouse' => $this->from->uuid, 'quantity' => 5, 'type' => 'hard'])));
    expect(InventoryReservation::where('uuid', $made[1]['uuid'])->first()->quantity + 0)->toBe(1);
});

test('a hold that outlived its order is stale, and letting it go changes no quantity', function () {
    $product = ($this->item)();
    $row     = ($this->stock)($product, 10);
    $order   = SalesOrder::create(['company_uuid' => $this->company, 'order_number' => 'SO-1', 'status' => 'fulfilled']);
    $hold    = InventoryReservation::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'warehouse_uuid' => $this->from->uuid, 'sales_order_uuid' => $order->uuid, 'quantity' => 4, 'status' => 'active', 'type' => 'hard']);
    $asked   = new HoldController();
    expect(controlSaid($asked->counts(controlAsk()))['views']['stale'])->toBe(1)->and(controlSaid($asked->show($hold->public_id))['backing'])->toBe(0);
    $before = StockTransaction::where('inventory_uuid', $row->uuid)->count();
    $done   = controlSaid($asked->release(controlAsk(['reason' => 'Order already fulfilled']), $hold->public_id))['done'];
    expect($done['freed'])->toBe(0)->and($row->refresh()->available_quantity)->toBe(10)->and(StockTransaction::where('inventory_uuid', $row->uuid)->count())->toBe($before)->and($hold->refresh()->release_reason)->toBe('Order already fulfilled');
});

test('part of a hold can go, and the job that ends holds says when it ran', function () {
    $product = ($this->item)();
    $row     = ($this->stock)($product, 10);
    $hold    = Holds::hold(['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->from->uuid, 'quantity' => 6, 'type' => 'soft', 'expires_at' => now()->addHour()])[0];
    Holds::release($hold, 2, 'Order changed');
    expect($hold->refresh()->quantity + 0)->toBe(4)->and($hold->status)->toBe('active')->and($row->refresh()->reserved_quantity)->toBe(4);
    $hold->update(['expires_at' => now()->subMinute()]);
    $this->artisan('pallet:release-expired-reservations');
    expect($hold->refresh()->status)->toBe('released')->and($hold->release_reason)->toBe('Expired')->and(Holds::lastRun()['released'])->toBe(1);
});

test('allocating pins a hold to locations and a pick list without freeing it', function () {
    $product = ($this->item)();
    $near    = ($this->bin)('A-01-01');
    $far     = ($this->bin)('Z-01-01');
    $home    = ($this->stock)($product, 5, ['bin_location_uuid' => $near->uuid]);
    $other   = ($this->stock)($product, 10, ['bin_location_uuid' => $far->uuid]);
    $hold    = Holds::hold(['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->from->uuid, 'quantity' => 5, 'type' => 'hard'])[0];
    $asked   = new HoldController();
    expect(collect(controlSaid($asked->choices($hold->public_id))['rows'])->pluck('free')->all())->toBe([5, 10]);
    expect($asked->allocate(controlAsk(['from' => [['inventory' => $home->uuid, 'quantity' => 3]]]), $hold->public_id)->getStatusCode())->not->toBe(200);
    $said = controlSaid($asked->allocate(controlAsk(['from' => [['inventory' => $home->uuid, 'quantity' => 3], ['inventory' => $other->uuid, 'quantity' => 2]]]), $hold->public_id));
    expect($said['state'])->toBe('allocated')->and($home->refresh()->reserved_quantity)->toBe(3)->and($other->refresh()->reserved_quantity)->toBe(2)->and(PickListItem::where('product_uuid', $product->uuid)->sum('quantity_requested') + 0)->toBe(5);
    expect(InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->sum('quantity') + 0)->toBe(5);
    InventoryReservation::where('product_uuid', $product->uuid)->update(['expires_at' => now()->subMinute()]);
    $this->artisan('pallet:release-expired-reservations');
    expect($home->refresh()->reserved_quantity)->toBe(3)->and($hold->refresh()->status)->toBe('active');
});

test('pasted transfer lines may be typed with a space', function () {
    $product = ($this->item)();
    $said    = controlSaid((new TransferController())->readLines(controlAsk(['text' => "{$product->sku} 4\nNOPE-1 3\n{$product->sku}, 2"])));
    expect(array_column($said['lines'], 'quantity'))->toBe([4, 2])->and($said['unknown'])->toBe(['NOPE-1 3']);
});
