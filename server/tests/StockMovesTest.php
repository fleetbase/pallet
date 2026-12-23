<?php

use Fleetbase\Pallet\Http\Controllers\AdjustmentRegisterController;
use Fleetbase\Pallet\Http\Controllers\KitBuildController;
use Fleetbase\Pallet\Http\Controllers\StockAdjustmentController;
use Fleetbase\Pallet\Http\Controllers\StockController;
use Fleetbase\Pallet\Http\Controllers\StockLedgerController;
use Fleetbase\Pallet\Http\Controllers\StockMoveController;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductKitComponent;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\PalletSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/*
 * Stock on hand: moves and put-away as one pair of movements, one endpoint for a scan,
 * views of what is there now and was there then, the ledger and whether it adds up,
 * adjustments with their rules, and kits built and broken.
 */
beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Stock DC', 'code' => 'W' . Str::random(6)]);
    $this->zone      = WarehouseZone::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'name' => 'Racks', 'code' => 'R']);
    $this->bin       = fn (string $name, array $more = []) => BinLocation::create($more + ['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'zone_uuid' => $this->zone->uuid, 'bin_number' => $name, 'capacity' => 100, 'status' => 'active']);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Panel ' . Str::random(4), 'sku' => 'S-' . Str::random(8)]);
    $this->stock     = function (Product $product, int $units, array $more = []) {
        $row = Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => 0, 'status' => 'active']);
        $units && $row->add($units, 'received');

        return $row;
    };
});

function wants(array $input = []): Request
{
    $request = Request::create('/', 'POST', $input);
    $request->setLaravelSession(app('session.store'));

    return $request;
}

function told($response): array
{
    return json_decode($response->getContent(), true);
}

test('a move writes one pair of movements, leaves the rest behind and can be undone', function () {
    $row  = ($this->stock)(($this->product)(), 30);
    $to   = ($this->bin)('A-01');
    $ctrl = new StockMoveController();
    $ask  = ['rows' => [['inventory' => $row->uuid, 'to' => $to->uuid, 'quantity' => 12]], 'reason' => 'Put away'];

    $look = told($ctrl->move(wants($ask + ['dry_run' => true])));
    expect($look['dry_run'])->toBeTrue()->and((int) $row->fresh()->quantity)->toBe(30);

    $done = told($ctrl->move(wants($ask)));
    $pair = StockTransaction::where('company_uuid', $this->company)->whereNotNull('pair_uuid')->get();
    expect((int) $row->fresh()->quantity)->toBe(18)
        ->and((int) Inventory::where('bin_location_uuid', $to->uuid)->sum('quantity'))->toBe(12)
        ->and($pair)->toHaveCount(2)->and((int) $pair->sum('quantity'))->toBe(0)->and($pair->pluck('pair_uuid')->unique())->toHaveCount(1)
        ->and($pair->pluck('transaction_type')->unique()->all())->toBe(['put_away'])
        ->and($done['moved'])->toBe(12);

    $one = told((new StockLedgerController())->show($pair->first()->public_id))['movement'];
    expect($one['pair']['rows'])->toHaveCount(1)->and($one['pair']['gap'])->toBeNull();

    (new Fleetbase\Pallet\Http\Controllers\ProductBulkController())->undo($done['change_set']['id']);
    expect((int) $row->fresh()->quantity)->toBe(30);
});

test('a move is refused over what is free or into a blocked location', function () {
    $row     = ($this->stock)(($this->product)(), 5);
    $blocked = tap(($this->bin)('B-01'))->forceFill(['blocked_at' => now(), 'stops_putaway' => true]);
    $blocked->save();
    $open    = ($this->bin)('B-02');
    $move    = fn ($to, $units) => (new StockMoveController())->move(wants(['rows' => [['inventory' => $row->uuid, 'to' => $to->uuid, 'quantity' => $units]]]));
    expect($move($open, 6)->getStatusCode())->toBe(422)->and($move($blocked, 5)->getStatusCode())->toBe(422)->and((int) $row->fresh()->quantity)->toBe(5);
});

test('one endpoint says what a scanned code is', function () {
    $product = ($this->product)(['barcode' => '8881234500017']);
    ($this->bin)('C-01');
    $scan = fn (string $code) => told((new StockMoveController())->scan(Request::create('/', 'GET', ['code' => $code, 'warehouse' => $this->warehouse->uuid])));
    expect($scan('C-01')['kind'])->toBe('location')->and($scan('8881234500017')['record']['uuid'])->toBe($product->uuid)->and($scan($product->sku)['kind'])->toBe('product')->and($scan('nothing-here')['kind'])->toBeNull();
});

test('stock is seen by product, by location and as it was on a date', function () {
    $product = ($this->product)(['unit_cost' => 200]);
    $row     = ($this->stock)($product, 20, ['bin_location_uuid' => ($this->bin)('D-01')->uuid]);
    $loose   = ($this->stock)($product, 4);
    ($this->bin)('D-02');
    StockTransaction::where('company_uuid', $this->company)->update(['created_at' => now()->subDays(10), 'transaction_created_at' => now()->subDays(10)]);
    $row->fresh()->deduct(5);
    $ctrl = new StockController();
    $get  = fn (array $by) => told($ctrl->index(wants($by)));

    $now = $get([]);
    expect($now['meta']['totals'])->toMatchArray(['on_hand' => 19, 'rows' => 2, 'products' => 1, 'value' => 3800])->and($now['data'][0]['kind'])->toBe('group')->and($now['data'][0]['on_hand'])->toBe(19);
    expect($get(['as_of' => now()->subDay()->toIso8601String()])['meta']['totals']['on_hand'])->toBe(24)
        ->and($get(['as_of' => now()->subDays(20)->toIso8601String()])['meta']['totals']['on_hand'])->toBe(0)
        ->and($get(['view' => 'unbinned'])['meta']['totals']['rows'])->toBe(1);
    $places = collect($get(['by' => 'location', 'empty' => 1])['data']);
    expect($places->where('kind', 'empty')->pluck('location')->all())->toBe(['D-02'])->and($places->where('kind', 'row'))->toHaveCount(2);
    expect(told($ctrl->show($loose->public_id))['stock']['on_hand'])->toBe(4);
});

test('low stock counts what can be sold and what is coming', function () {
    $product = ($this->product)(['reorder_point' => 10, 'max_quantity' => 40]);
    ($this->stock)($product, 6);
    $rows = told((new StockController())->index(wants(['view' => 'low'])))['data'];
    expect($rows)->toHaveCount(1)->and($rows[0])->toMatchArray(['available' => 6, 'short' => 4, 'order' => 34, 'suggestion' => 'order']);
    (new StockController())->reorder(wants(['rows' => [['product' => $product->uuid, 'warehouse' => $this->warehouse->uuid]], 'reorder_point' => 3]));
    expect(told((new StockController())->index(wants(['view' => 'low'])))['data'])->toBe([]);
});

test('expired rows are written off, each as its own adjustment, and reserved units stay', function () {
    $product = ($this->product)(['unit_cost' => 100]);
    $batch   = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'batch_number' => 'L-1', 'quantity' => 8, 'expiry_date_at' => now()->subDay()]);
    $row     = ($this->stock)($product, 8, ['batch_uuid' => $batch->uuid, 'expiry_date_at' => now()->subDay()]);
    $row->fresh()->reserve(2);
    $ctrl = new StockController();
    $look = told($ctrl->writeOff(wants(['rows' => [$row->uuid], 'dry_run' => true])));
    expect($look['rows'][0])->toMatchArray(['quantity' => 6, 'after' => 2, 'reserved' => 2])->and((int) $row->fresh()->quantity)->toBe(8);
    $done = told($ctrl->writeOff(wants(['rows' => [$row->uuid], 'reason_code' => 'Expired', 'disposal' => 'Destroyed'])));
    expect($done['posted'])->toBe(1)->and((int) $row->fresh()->quantity)->toBe(2)->and(StockAdjustment::where('inventory_uuid', $row->uuid)->first()->disposal)->toBe('Destroyed');
});

test('the ledger sums to what is on hand, and leftovers of a removed row can be put aside', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 9);
    $row->fresh()->reserve(3);
    $gone = ($this->stock)($product, 0);
    StockTransaction::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'inventory_uuid' => $gone->uuid, 'transaction_type' => 'adjusted', 'quantity' => 2]);
    $ctrl = new StockLedgerController();
    expect($ctrl->archive(wants(['row' => $gone->uuid]))->getStatusCode())->toBe(422);
    $gone->toBase()->where('uuid', $gone->uuid)->update(['deleted_at' => now()]);

    $state = told($ctrl->reconcile());
    expect($state['rows'])->toHaveCount(1)->and($state['rows'][0])->toMatchArray(['on_hand' => 9, 'ledger' => 9, 'naive' => 12, 'off' => 0])->and($state['orphans'])->toHaveCount(1);
    expect(told($ctrl->archive(wants(['row' => $gone->uuid])))['rows'])->toBe(1)->and(told($ctrl->reconcile())['orphans'])->toBe([]);

    $list = told($ctrl->index(wants([])));
    expect($list['meta']['totals'])->toMatchArray(['in' => 9, 'out' => 0, 'holds' => 1])->and(told($ctrl->counts(wants([])))['receipts'])->toBe(1);
});

test('a reason carries its rules, units are held while it waits, and the preview must still be true', function () {
    PalletSettings::save(['adjustments' => ['approval_above' => 5, 'reason_rules' => [['code' => 'Damaged', 'direction' => 'decrease', 'evidence' => 'note', 'approval' => 'limit'], ['code' => 'Data entry error', 'evidence' => 'none', 'approval' => 'always']]]]);
    // the sheet reads comments, which core's own migrations make
    Illuminate\Support\Facades\Schema::hasTable('comments') || Illuminate\Support\Facades\Schema::create('comments', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'company_uuid', 'author_uuid', 'subject_uuid', 'subject_type', 'parent_comment_uuid', 'content'] as $column) {
            $table->string($column)->nullable();
        }
        $table->timestamps();
        $table->softDeletes();
    });
    $this->warehouse->forceFill(['manager_uuid' => (string) Str::uuid()])->save();
    $product = ($this->product)();
    $row     = ($this->stock)($product, 20);
    $ctrl    = new StockAdjustmentController();
    $ask     = fn (array $more) => $ctrl->createRecord(wants(['stock_adjustment' => $more + ['product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'type' => 'remove', 'quantity' => 2]]));

    expect($ask(['reason_code' => 'Damaged'])->getStatusCode())->toBe(422);
    $ask(['reason_code' => 'Damaged', 'note' => 'Bent']);
    expect((int) $row->fresh()->quantity)->toBe(18)->and($ask(['reason_code' => 'Lost', 'expected_before' => 20])->getStatusCode())->toBe(422);

    $ask(['reason_code' => 'Damaged', 'note' => 'Bent', 'quantity' => 8]);
    $waiting = StockAdjustment::where('company_uuid', $this->company)->where('status', 'pending')->first();
    expect((int) $row->fresh()->available_quantity)->toBe(10)->and($waiting->number)->toBe('ADJ-000002');
    $sheet = told((new AdjustmentRegisterController())->show($waiting->number))['adjustment'];
    expect($sheet['held']['quantity'])->toBe(8)->and($sheet['after_now'])->toBe(10);
    $ctrl->reject(wants(['reason' => 'No']), $waiting->uuid);
    expect((int) $row->fresh()->available_quantity)->toBe(18)->and(InventoryReservation::where('inventory_uuid', $row->uuid)->where('status', 'active')->count())->toBe(0);

    $ask(['reason_code' => 'Data entry error', 'quantity' => 1]);
    $second = StockAdjustment::where('company_uuid', $this->company)->where('status', 'pending')->first();
    $ctrl->approve($second->uuid);
    expect((int) $row->fresh()->quantity)->toBe(17);

    // later than an undo, a reversal goes through the same limits
    PalletSettings::save(['adjustments' => ['approval_above' => 1]]);
    $first = StockAdjustment::where('number', 'ADJ-000001')->where('company_uuid', $this->company)->first();
    StockAdjustment::where('uuid', $first->uuid)->toBase()->update(['created_at' => now()->subHour()]);
    $ctrl->reverse($first->uuid);
    expect((int) $row->fresh()->quantity)->toBe(17)->and($first->fresh()->reversal->status)->toBe('pending')->and($ctrl->reverse($first->uuid)->getStatusCode())->toBe(422);
    $ctrl->reject(wants(['reason' => 'No']), $first->fresh()->reversal->uuid);
    $ctrl->reverse($first->uuid);
    expect($first->fresh()->reversal->status)->toBe('pending');

    $counts = told((new AdjustmentRegisterController())->counts(wants([])));
    expect($counts)->toMatchArray(['rejected' => 2, 'posted' => 2, 'pending' => 1]);
});

test('kits are built from their parts with the cost of both, and broken with what came out damaged', function () {
    $kit  = ($this->product)(['is_kit' => true]);
    $part = ($this->product)(['unit_cost' => 100]);
    ProductKitComponent::create(['company_uuid' => $this->company, 'kit_product_uuid' => $kit->uuid, 'component_product_uuid' => $part->uuid, 'quantity' => 4]);
    $stock = ($this->stock)($part, 10);
    $shelf = ($this->bin)('K-01');
    $ctrl  = new KitBuildController();

    $plan = told($ctrl->plan(wants(['kit' => $kit->uuid, 'warehouse' => $this->warehouse->uuid, 'quantity' => 3])));
    expect($plan['buildable'])->toBe(2)->and($plan['lines'][0]['short'])->toBe(2);
    $draft = told($ctrl->store(wants(['kit' => $kit->uuid, 'warehouse' => $this->warehouse->uuid, 'quantity' => 3, 'location' => $shelf->uuid, 'labour_cost' => 50])))['build'];
    expect($draft['number'])->toBe('KB-0001')->and($ctrl->post($draft['uuid'])->getStatusCode())->toBe(422)->and((int) $stock->fresh()->quantity)->toBe(10);
    $ctrl->update(wants(['kit' => $kit->uuid, 'warehouse' => $this->warehouse->uuid, 'quantity' => 2, 'location' => $shelf->uuid, 'labour_cost' => 50]), $draft['uuid']);
    $built = told($ctrl->post($draft['uuid']))['build'];
    $row   = Inventory::where('product_uuid', $kit->uuid)->first();
    expect($built['unit_cost'])->toEqual(450)->and((int) $row->quantity)->toBe(2)->and($row->bin_location_uuid)->toBe($shelf->uuid)->and((float) $row->unit_cost)->toBe(450.0)->and((int) $stock->fresh()->quantity)->toBe(2);
    expect(told($ctrl->show('KB-0001'))['build']['ledger'])->toHaveCount(2);

    $ctrl->store(wants(['kind' => 'break', 'kit' => $kit->uuid, 'row' => $row->uuid, 'quantity' => 1, 'reason' => 'Returned', 'lines' => [['product_uuid' => $part->uuid, 'damaged' => 1]], 'post' => true]));
    expect((int) $row->fresh()->quantity)->toBe(1)->and((int) Inventory::where('product_uuid', $part->uuid)->sum('quantity'))->toBe(5)->and(StockAdjustment::where('product_uuid', $part->uuid)->first()->reference)->toBe('KB-0002');
});
