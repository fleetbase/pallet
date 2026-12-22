<?php

use Fleetbase\Pallet\Http\Controllers\ReceivingController;
use Fleetbase\Pallet\Models\Discrepancy;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\LandedCost;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\Receipt;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\AverageCost;
use Fleetbase\Pallet\Support\Gs1;
use Fleetbase\Pallet\Support\LandedCosts;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\PurchaseClosing;
use Fleetbase\Pallet\Support\Receiving;
use Fleetbase\Pallet\Support\ReceivingSheet;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\SupplierReturns;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * A delivery from the dock to its costs: lots, serials, expiry, quarantine, over and short,
 * taking a receipt back, returns to the supplier, landed costs and ending the order.
 */
beforeEach(function () {
    Mail::fake();
    peopleTables();
    Schema::hasTable('comments') || Schema::create('comments', function ($blueprint) {
        $blueprint->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'author_uuid', 'parent_comment_uuid', 'subject_uuid', 'subject_type', 'content', 'tags', 'meta', '_key'] as $column) {
            $blueprint->text($column)->nullable();
        }
        $blueprint->timestamps();
        $blueprint->softDeletes();
    });
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Receiving DC', 'code' => 'R' . Str::random(6), 'status' => 'active']);
    $this->supplier  = Supplier::create(['company_uuid' => $this->company, 'name' => 'Steel Test Supply', 'email' => 'orders@steel.test']);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Part ' . Str::random(4), 'sku' => 'RC-' . Str::random(8)]);
    $this->order     = function (array $lines, array $more = []) {
        $order = PurchaseOrder::create($more + ['company_uuid' => $this->company, 'supplier_uuid' => $this->supplier->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'currency' => PalletSettings::currency(), 'status' => 'sent', 'order_number' => 'PO-' . Str::random(6)]);
        foreach ($lines as [$product, $units, $cost]) {
            PurchaseOrderItem::create(['company_uuid' => $this->company, 'purchase_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'quantity_received' => 0, 'unit_cost' => $cost, 'unit_price' => $cost, 'status' => 'pending']);
        }

        return $order->fresh();
    };
    $this->take = fn (PurchaseOrder $order, array $line, array $more = []) => Receiving::post($order->fresh(), $more + ['lines' => [$line + ['item' => $order->items->first()->uuid]]]);
    $this->hand = fn (Product $product) => (int) Inventory::where('product_uuid', $product->uuid)->sum('quantity');
});

test('receiving: a receipt writes stock, a ledger row, the order, the supplier cost and the average, together', function () {
    $product = ($this->product)();
    ProductSupplier::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'supplier_uuid' => $this->supplier->uuid, 'unit_cost' => 400, 'currency' => PalletSettings::currency()]);
    $order   = ($this->order)([[$product, 10, 500]]);
    $receipt = ($this->take)($order, ['quantity' => 6], ['delivery_note' => 'DN-1']);
    $ledger  = StockTransaction::where('product_uuid', $product->uuid)->where('transaction_type', 'received')->get();

    expect($receipt->number)->toBe('RC-0001')->and($receipt->status)->toBe('posted')->and((int) $receipt->units)->toBe(6)->and((float) $receipt->value)->toBe(3000.0)
        ->and($order->fresh()->status)->toBe('partial')->and(($this->hand)($product))->toBe(6)->and($ledger)->toHaveCount(1)->and((int) $ledger[0]->quantity)->toBe(6)->and(data_get($ledger[0]->meta, 'receipt'))->toBe('RC-0001')
        ->and((float) AverageCost::now($product->uuid)['average'])->toBe(500.0)->and((float) ProductSupplier::where('product_uuid', $product->uuid)->value('unit_cost'))->toBe(500.0);

    expect(($this->take)($order, ['quantity' => 4])->number)->toBe('RC-0002')->and($order->fresh()->status)->toBe('received')->and(fn () => ($this->take)($order, ['quantity' => 1]))->toThrow(RuntimeException::class);
});

test('receiving: a draft is kept and posts under its own number, and writes no stock', function () {
    $product = ($this->product)();
    $order   = ($this->order)([[$product, 10, 500]]);
    $line    = ['item' => $order->items->first()->uuid, 'quantity' => 3];
    $draft   = Receiving::saveDraft($order, ['lines' => [$line], 'delivery_note' => 'DN-7']);

    expect(($this->hand)($product))->toBe(0)->and($order->fresh()->status)->toBe('sent')->and(ReceivingSheet::show($order->fresh())['receipt'])->toMatchArray(['number' => $draft->number, 'is_saved' => true, 'delivery_note' => 'DN-7']);
    expect(Receiving::post($order->fresh(), ['lines' => [$line]])->uuid)->toBe($draft->uuid)->and(Receipt::where('purchase_order_uuid', $order->uuid)->count())->toBe(1);
});

test('receiving: lots and expiry are asked for, and a line may come in two lots', function () {
    $product = ($this->product)(['is_lot_tracked' => true, 'is_perishable' => true]);
    $order   = ($this->order)([[$product, 10, 100]]);
    $far     = now()->addYear()->format('Y-m-d');

    expect(fn () => ($this->take)($order, ['quantity' => 10]))->toThrow(RuntimeException::class, 'lot-tracked')->and(($this->hand)($product))->toBe(0)
        ->and(fn () => ($this->take)($order, ['quantity' => 10, 'lots' => [['lot' => 'A', 'quantity' => 4, 'expires' => $far]]]))->toThrow(RuntimeException::class, '4 of the 10');
    ($this->take)($order, ['quantity' => 10, 'lots' => [['lot' => 'A', 'quantity' => 4, 'expires' => $far], ['lot' => 'B', 'quantity' => 6, 'expires' => $far]]]);

    expect(Inventory::where('product_uuid', $product->uuid)->orderBy('lot_number')->pluck('quantity', 'lot_number')->map(fn ($n) => (int) $n)->all())->toBe(['A' => 4, 'B' => 6]);
});

test('receiving: serials are counted, refused twice and refused when already in stock', function () {
    $product = ($this->product)(['is_serialized' => true]);
    $order   = ($this->order)([[$product, 4, 100]]);

    expect(fn () => ($this->take)($order, ['quantity' => 2, 'serials' => ['S1']]))->toThrow(RuntimeException::class, '2 serials are needed')
        ->and(fn () => ($this->take)($order, ['quantity' => 2, 'serials' => ['S1', 'S1']]))->toThrow(RuntimeException::class, 'twice');
    ($this->take)($order, ['quantity' => 2, 'serials' => ['S1', 'S2']]);
    expect(Inventory::where('product_uuid', $product->uuid)->pluck('quantity')->map(fn ($n) => (int) $n)->all())->toBe([1, 1])
        ->and(fn () => ($this->take)($order, ['quantity' => 1, 'serials' => ['S2']]))->toThrow(RuntimeException::class, 'already in stock')
        ->and(array_column(ReceivingSheet::serials(['S1', 'N', 'N']), 'is_twice'))->toBe([false, false, true]);
});

test('receiving: more than ordered needs accepting, and above the tolerance a decision on the line', function () {
    $product = ($this->product)();
    $order   = ($this->order)([[$product, 100, 100]]);

    expect(Receiving::plan($order, ['lines' => [['item' => $order->items->first()->uuid, 'quantity' => 103]]])['confirm'])->toHaveCount(1)
        ->and(fn () => ($this->take)($order, ['quantity' => 103]))->toThrow(RuntimeException::class, 'more than ordered')
        ->and(fn () => ($this->take)($order, ['quantity' => 120]))->toThrow(RuntimeException::class, '5% over-receipt tolerance')->and(($this->hand)($product))->toBe(0);
    ($this->take)($order, ['quantity' => 105, 'refused' => 15], ['accept_over' => true]);

    expect(($this->hand)($product))->toBe(105)->and($order->fresh()->status)->toBe('received')
        ->and(Discrepancy::where('purchase_order_uuid', $order->uuid)->where('type', 'over')->orderByDesc('quantity')->pluck('resolution', 'quantity')->all())->toBe([15 => 'refused', 5 => 'accepted']);
});

test('receiving: damaged and checked goods are held, and short shelf life waits for an answer', function () {
    $plain = ($this->product)();
    $order = ($this->order)([[$plain, 10, 100]]);
    $hurt  = ['quantity' => 10, 'damaged' => 2, 'damage' => ['reason' => 'Wet', 'action' => 'return', 'files' => [(string) Str::uuid()]]];

    expect(fn () => ($this->take)($order, ['damage' => ['reason' => 'Wet']] + $hurt))->toThrow(RuntimeException::class, 'photo');
    $receipt = ($this->take)($order, $hurt);
    expect([(int) $receipt->accepted, (int) $receipt->damaged])->toBe([8, 2])->and((int) Inventory::where('product_uuid', $plain->uuid)->where('status', StockControl::HELD)->sum('quantity'))->toBe(2)
        ->and(Discrepancy::where('purchase_order_uuid', $order->uuid)->value('status'))->toBe('open');

    $checked = ($this->product)(['requires_quality_check' => true]);
    expect((int) ($this->take)(($this->order)([[$checked, 5, 100]]), ['quantity' => 5])->quarantined)->toBe(5);

    $milk  = ($this->product)(['is_perishable' => true, 'min_receive_days' => 60]);
    $other = ($this->order)([[$milk, 5, 100]]);
    $soon  = ['quantity' => 5, 'expires' => now()->addDays(20)->format('Y-m-d')];
    expect(fn () => ($this->take)($other, $soon))->toThrow(RuntimeException::class, '20 days left')->and((int) ($this->take)($other, $soon + ['shelf' => 'quarantine'])->quarantined)->toBe(5);
});

test('receiving: a refused line leaves nothing of the whole receipt behind', function () {
    [$good, $lot] = [($this->product)(), ($this->product)(['is_lot_tracked' => true])];
    $order        = ($this->order)([[$good, 5, 100], [$lot, 5, 100]]);
    $lines        = $order->items->map(fn ($item) => ['item' => $item->uuid, 'quantity' => 5])->all();

    expect(fn () => Receiving::post($order, ['lines' => $lines]))->toThrow(RuntimeException::class)->and(($this->hand)($good))->toBe(0)->and(Receipt::where('purchase_order_uuid', $order->uuid)->count())->toBe(0);
});

test('receiving: a receipt is reversed while its units are untouched, and not after', function () {
    $product = ($this->product)();
    $order   = ($this->order)([[$product, 10, 500]]);
    $receipt = ($this->take)($order, ['quantity' => 10]);

    expect(fn () => Receiving::reverse($receipt, ''))->toThrow(RuntimeException::class, 'Say why');
    Receiving::reverse($receipt, 'Wrong order');
    expect(($this->hand)($product))->toBe(0)->and($order->fresh()->status)->toBe('sent')->and((int) $order->items()->value('quantity_received'))->toBe(0)->and((int) StockTransaction::where('product_uuid', $product->uuid)->sum('quantity'))->toBe(0);

    $again = ($this->take)($order, ['quantity' => 10]);
    StockControl::change(Inventory::where('product_uuid', $product->uuid)->where('quantity', '>', 0)->first(), -1, 'adjusted', ['reason' => 'Used']);
    expect(fn () => Receiving::reverse($again, 'Late'))->toThrow(RuntimeException::class, 'still free');
});

test('returns: units are put aside, leave with a ledger row and are settled by the credit', function () {
    $product = ($this->product)();
    $order   = ($this->order)([[$product, 10, 500]]);
    ($this->take)($order, ['quantity' => 10, 'damaged' => 3, 'damage' => ['reason' => 'Wet', 'action' => 'return', 'files' => ['x']]]);
    $hurt = collect(SupplierReturns::returnable($order->fresh())['lines'])->firstWhere('state', 'damaged');
    $line = ['receipt_line' => $hurt['receipt_line'], 'quantity' => 3, 'reason' => 'Wet'];

    expect(fn () => SupplierReturns::save($order->fresh(), ['lines' => [$line]], true))->toThrow(RuntimeException::class, 'RMA')
        ->and(fn () => SupplierReturns::save($order->fresh(), ['rma_number' => 'R1', 'lines' => [['quantity' => 4] + $line]], true))->toThrow(RuntimeException::class, '3 can go back');
    $return = SupplierReturns::save($order->fresh(), ['rma_number' => 'R1', 'lines' => [$line]], true);
    expect($return->number)->toBe('RTS-0001')->and($return->status)->toBe('awaiting_pickup')->and(($this->hand)($product))->toBe(10)->and(Discrepancy::where('purchase_order_uuid', $order->uuid)->value('status'))->toBe('returning');

    SupplierReturns::cancel($return);
    expect(($this->hand)($product))->toBe(10)->and(Discrepancy::where('purchase_order_uuid', $order->uuid)->value('status'))->toBe('open');

    $return = SupplierReturns::ship(SupplierReturns::save($order->fresh(), ['rma_number' => 'R2', 'lines' => [$line]], true));
    expect(($this->hand)($product))->toBe(7)->and((int) StockTransaction::where('product_uuid', $product->uuid)->where('transaction_type', 'returned_to_supplier')->sum('quantity'))->toBe(-3)
        ->and(fn () => SupplierReturns::credit($return, ['amount' => 1500]))->toThrow(RuntimeException::class);
    expect(SupplierReturns::credit($return, ['reference' => 'CN-1', 'amount' => 1500])->status)->toBe('credited')->and(Discrepancy::where('purchase_order_uuid', $order->uuid)->value('status'))->toBe('closed')->and($order->fresh()->status)->toBe('received');
});

test('returns: a replacement asks for the units again', function () {
    $product = ($this->product)();
    $order   = ($this->order)([[$product, 10, 500]]);
    ($this->take)($order, ['quantity' => 10]);
    $line = SupplierReturns::returnable($order->fresh())['lines'][0];
    SupplierReturns::ship(SupplierReturns::save($order->fresh(), ['rma_number' => 'R1', 'settle_as' => 'replacement', 'lines' => [['receipt_line' => $line['receipt_line'], 'quantity' => 4, 'reason' => 'Faulty']]], true));

    expect($order->fresh()->status)->toBe('partial')->and($order->items()->first()->outstanding_quantity)->toBe(4)->and(($this->hand)($product))->toBe(6);
});

test('landed costs: they raise what stock cost and never how much there is, and come off again', function () {
    [$a, $b] = [($this->product)(), ($this->product)()];
    $order   = ($this->order)([[$a, 10, 300], [$b, 10, 100]]);
    Receiving::post($order, ['lines' => $order->items->map(fn ($item) => ['item' => $item->uuid, 'quantity' => 10])->all()]);
    // half of A is gone before the freight bill comes
    StockControl::change(Inventory::where('product_uuid', $a->uuid)->first(), -5, 'adjusted', ['reason' => 'Used']);
    $cost = ['type' => 'freight', 'amount' => 1000, 'allocate_by' => 'value'];
    $plan = LandedCosts::preview($order->fresh(), [$cost]);

    expect(array_column($plan['lines'], 'landed'))->toBe([750, 250])->and($plan['to_used'])->toBe(375)->and($plan['to_stock'])->toBe(625);
    $made = LandedCosts::post($order->fresh(), [$cost]);
    expect((float) Inventory::where('product_uuid', $a->uuid)->value('unit_cost'))->toBe(375.0)->and((float) Inventory::where('product_uuid', $b->uuid)->value('unit_cost'))->toBe(125.0)->and(($this->hand)($a))->toBe(5)->and(($this->hand)($b))->toBe(10);

    LandedCosts::reverse($made[0]);
    expect((float) Inventory::where('product_uuid', $a->uuid)->value('unit_cost'))->toBe(300.0)->and(LandedCost::where('uuid', $made[0]->uuid)->value('status'))->toBe('reversed')->and(fn () => LandedCosts::reverse($made[0]))->toThrow(RuntimeException::class);
    expect(implode(' ', LandedCosts::preview($order->fresh(), [['allocate_by' => 'weight'] + $cost])['problems']))->toContain('no weight')
        ->and(LandedCosts::preview($order->fresh(), [['allocate_by' => 'manual', 'shares' => [$order->items->first()->uuid => 400]] + $cost])['problems'])->toHaveCount(1);
});

test('closing: cancel, close short, close and reopen each only where they apply', function () {
    $product = ($this->product)();
    $fresh   = ($this->order)([[$product, 10, 100]]);
    expect(fn () => PurchaseClosing::closeShort($fresh, ['reason' => 'x']))->toThrow(RuntimeException::class, 'Cancel it instead')->and(PurchaseClosing::cancel($fresh, ['reason' => 'No longer needed'])->status)->toBe('cancelled');

    $order = ($this->order)([[$product, 10, 100]]);
    ($this->take)($order, ['quantity' => 6]);
    expect(fn () => PurchaseClosing::cancel($order))->toThrow(RuntimeException::class, '6 units')->and(fn () => PurchaseClosing::close($order))->toThrow(RuntimeException::class, 'not received in full');
    $order = PurchaseClosing::closeShort($order, ['reason' => 'Arrived too late']);
    expect($order->status)->toBe('closed_short')->and($order->items()->first()->outstanding_quantity)->toBe(0)->and(($this->hand)($product))->toBe(6)->and(fn () => LandedCosts::post($order, [['type' => 'freight', 'amount' => 5]]))->toThrow(RuntimeException::class, 'Reopen');
    $order = PurchaseClosing::reopen($order, 'It came after all');
    expect($order->status)->toBe('partial')->and($order->items()->first()->outstanding_quantity)->toBe(4);
    ($this->take)($order, ['quantity' => 4]);
    expect(PurchaseClosing::close($order)->status)->toBe('closed');
    Mail::assertNothingSent();
});

test('receiving: old orders close by themselves only when the company asked', function () {
    $order = ($this->order)([[($this->product)(), 1, 100]]);
    ($this->take)($order, ['quantity' => 1]);
    DB::table('pallet_receipts')->where('purchase_order_uuid', $order->uuid)->update(['posted_at' => now()->subDays(40)]);

    expect(PurchaseClosing::closeOld($this->company))->toBe(0);
    PalletSettings::save(['receiving' => ['auto_close_days' => 30]]);
    expect(PurchaseClosing::closeOld($this->company))->toBe(1)->and($order->fresh()->status)->toBe('closed');
});

test('receiving: a label gives its item, lot, expiry and serial', function () {
    $read = Gs1::read('(01)09506000134352(17)271231(10)LOT7');
    expect($read['gtin'])->toBe('09506000134352')->and($read['lot'])->toBe('LOT7')->and($read['expires'])->toBe('2027-12-31')->and(Gs1::read('HELLO'))->toBeNull();

    $product = ($this->product)(['barcode' => '9506000134352', 'is_lot_tracked' => true]);
    $order   = ($this->order)([[$product, 5, 100]]);
    expect(ReceivingSheet::scan($order, '(01)09506000134352(17)271231(10)LOT7'))->toMatchArray(['kind' => 'line', 'lot' => 'LOT7'])->and(ReceivingSheet::scan($order, 'no-such')['kind'])->toBe('nothing')->and(ReceivingSheet::scan($order, $product->sku)['kind'])->toBe('line');
});

test('receiving: every answer of the controller can be read after the work is done', function () {
    $product = ($this->product)(['is_perishable' => true]);
    $order   = ($this->order)([[$product, 10, 500]]);
    $api     = new ReceivingController();
    $say     = function ($response) {
        expect($response->getStatusCode())->toBe(200, (string) $response->getContent());

        return json_decode($response->getContent(), true);
    };
    $line = ['item' => $order->items->first()->uuid, 'quantity' => 6, 'expires' => now()->addYear()->toDateString(), 'refused' => 2, 'refused_for' => 'shelf_life'];
    $say($api->post(new Request(['lines' => [$line]]), $order->uuid));
    expect(Discrepancy::where('purchase_order_uuid', $order->uuid)->pluck('type')->all())->toBe(['shelf_life']);

    $answer = $say($api->postCosts(new Request(['costs' => [['type' => 'freight', 'amount' => 600, 'allocate_by' => 'value']]]), $order->uuid));
    expect((float) $answer['amount'])->toBe(600.0)->and($answer['products'])->toBe(1);
    $say($api->costs($order->uuid));
    $say($api->closing($order->uuid));
    $say($api->reverseCost(LandedCost::where('purchase_order_uuid', $order->uuid)->value('uuid')));
});

test('permissions: accepting above the tolerance, reversing, closing and cancelling each ask for their own, never for a role', function () {
    $person = function (string $name) {
        $uuid = (string) Str::uuid();
        DB::table('users')->insert(['uuid' => $uuid, 'public_id' => 'user_' . Str::random(10), 'company_uuid' => $this->company, 'name' => $name, 'email' => Str::random(8) . '@pallet.test', 'created_at' => now()]);
        DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $uuid, 'status' => 'active', 'created_at' => now()]);

        return $uuid;
    };
    [$receiver, $lead] = [$person('Receiver'), $person('Lead')];
    allow('receive purchase-order', $receiver, $lead);
    foreach (['accept-over-receipt-for', 'reverse-receipt-for', 'close', 'cancel'] as $action) {
        allow("{$action} purchase-order", $lead);
    }
    $as    = fn (string $user) => session(['user' => $user]);
    $order = ($this->order)([[($this->product)(), 100, 500]]);
    $take  = fn () => ($this->take)($order, ['quantity' => 120, 'over' => 'accept']);

    // running the warehouse gives no more than the permission does
    $this->warehouse->update(['manager_uuid' => $receiver]);
    $as($receiver);
    expect($take)->toThrow(RuntimeException::class, 'Anyone with permission to accept over-receipts')->and(ReceivingSheet::show($order->fresh())['settings']['can_accept_over'])->toBeFalse()
        ->and(PurchaseClosing::refusal($order->fresh(), 'cancel'))->toContain('do not have permission to cancel purchase orders')
        ->and(Fleetbase\Pallet\Support\Access::people(Receiving::ACCEPT_OVER)->pluck('uuid')->all())->toBe([$lead]);

    $as($lead);
    expect(PurchaseClosing::refusal($order->fresh(), 'cancel'))->toBeNull();
    $receipt = $take();
    expect(PurchaseClosing::refusal($order->fresh(), 'close'))->toBeNull();

    $as($receiver);
    expect(PurchaseClosing::refusal($order->fresh(), 'close'))->toContain('do not have permission to close')->and(fn () => Receiving::reverse($receipt, 'Wrong order'))->toThrow(RuntimeException::class, 'do not have permission');
    $as($lead);
    Receiving::reverse($receipt, 'Wrong order');
    expect($receipt->fresh()->status)->toBe('reversed');
});
