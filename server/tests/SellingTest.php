<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Pallet\Http\Controllers\SalesOrderController;
use Fleetbase\Pallet\Http\Controllers\SalesPublicController;
use Fleetbase\Pallet\Http\Controllers\SellingController;
use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\CustomerTerm;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\PickListItem;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Backorders;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Holds;
use Fleetbase\Pallet\Support\OrderAllocation;
use Fleetbase\Pallet\Support\SalesApprovals;
use Fleetbase\Pallet\Support\SalesCancelling;
use Fleetbase\Pallet\Support\SalesDocument;
use Fleetbase\Pallet\Support\SalesMail;
use Fleetbase\Pallet\Support\SalesTimeline;
use Fleetbase\Pallet\Support\Selling;
use Fleetbase\Pallet\Support\StaleOrder;
use Fleetbase\Pallet\Support\Transfers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Selling: orders and their figures, holding stock by rule and by hand, short lines and what is
 * decided about them, reserving, cancelling after work has started, and what extensions add.
 */
beforeEach(function () {
    Mail::fake();
    Notification::fake();
    app()->register(Barryvdh\DomPDF\ServiceProvider::class);
    peopleTables();
    Schema::hasTable('comments') || Schema::create('comments', function ($blueprint) {
        $blueprint->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'author_uuid', 'parent_comment_uuid', 'subject_uuid', 'subject_type', 'content', 'tags', 'meta', '_key'] as $column) {
            $blueprint->text($column)->nullable();
        }
        $blueprint->timestamps();
        $blueprint->softDeletes();
    });
    Extensions::forget();
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->here     = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Selling DC', 'code' => 'S' . Str::random(6), 'status' => 'active']);
    $this->there    = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Other DC', 'code' => 'O' . Str::random(6), 'status' => 'active']);
    $this->customer = Contact::create(['company_uuid' => $this->company, 'name' => 'Ace Test Fixtures', 'email' => 'jason@ace.test', 'type' => 'customer']);
    $this->product  = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Shelf ' . Str::random(4), 'sku' => 'SO-' . Str::random(8), 'sale_price' => 3500]);
    $this->stock    = function (Product $product, int $units, array $more = []) {
        return Inventory::create($more + ['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->here->uuid, 'quantity' => $units, 'reserved_quantity' => 0, 'available_quantity' => $units, 'status' => 'available', 'received_at' => now()->subMonth()]);
    };
    $this->order = function (array $lines, array $more = [], bool $place = true) {
        $order = Selling::save(null, $more + ['customer_uuid' => $this->customer->uuid, 'warehouse_uuid' => $this->here->uuid, 'ship_to' => ['line' => '1 Test Road', 'city' => 'Singapore'], 'currency' => 'SGD', 'ship_by' => now()->addDays(3)->format('Y-m-d'), 'lines' => array_map(fn ($line) => ['product_uuid' => $line[0]->uuid, 'quantity' => $line[1], 'unit_price' => $line[2] ?? 1000], $lines)]);

        return $place ? Selling::place($order) : $order;
    };
    $this->user = function (string $name) {
        $uuid = (string) Str::uuid();
        DB::table('users')->insert(['uuid' => $uuid, 'public_id' => 'user_' . Str::random(10), 'company_uuid' => $this->company, 'name' => $name, 'email' => Str::random(8) . '@pallet.test', 'created_at' => now()]);
        DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $uuid, 'status' => 'active', 'created_at' => now()]);

        return $uuid;
    };
});

afterEach(fn () => Extensions::forget());

function selling(array $input = [], string $method = 'POST'): Request
{
    $request = Request::create('/', $method, $input);
    $request->setLaravelSession(app('session.store'));

    return $request;
}

test('selling: an order adds up to what the board says, shipping taxed with it', function () {
    $line   = fn ($units, $price, $discount = 0) => ['quantity' => $units, 'unit_price' => $price, 'discount' => $discount, 'tax_name' => 'GST 9%', 'tax_rate' => 9];
    $totals = Selling::totals([$line(80, 3500, 5), $line(16, 8000), $line(24, 2083.3334)], 4500);

    expect($totals['units'])->toBe(120)->and($totals['net'])->toBe(444000)->and($totals['discounts'])->toBe(14000)->and($totals['tax'])->toBe(40365)->and($totals['total'])->toBe(488865);
});

test('selling: orders are numbered in order and start as drafts that hold and claim nothing', function () {
    $product = ($this->product)();
    ($this->stock)($product, 10);
    $draft  = ($this->order)([[$product, 10]], [], false);
    $second = ($this->order)([[$product, 4]]);
    $prefix = 'SO-' . now()->format('ym') . '-';

    expect($draft->order_number)->toBe("{$prefix}0001")->and($second->order_number)->toBe("{$prefix}0002")->and($draft->status)->toBe('draft')->and($second->status)->toBe('pending');
    $state = SalesDocument::state();
    expect($state['entries']->keys()->all())->toBe([$second->uuid])->and($state['stages'][$second->uuid])->toBe('to_allocate');
    expect(fn () => OrderAllocation::allocate($draft))->toThrow(RuntimeException::class, 'draft');
});

test('selling: an order cannot be placed while something is missing, and says what', function () {
    $product = ($this->product)(['name' => 'Panel']);
    $order   = Selling::save(null, ['warehouse_uuid' => $this->here->uuid, 'lines' => [['product_uuid' => $product->uuid, 'quantity' => 2, 'unit_price' => null]]]);

    expect(Selling::problems($order))->toBe(['Pick a customer first.', 'Say where it ships to.', 'Panel has no price.'])->and(fn () => Selling::place($order))->toThrow(RuntimeException::class);
});

test('selling: going over the credit limit waits for anyone who may approve sales orders', function () {
    CustomerTerm::create(['company_uuid' => $this->company, 'customer_uuid' => $this->customer->uuid, 'credit_limit' => 50000, 'currency' => 'SGD']);
    $product = ($this->product)();
    ($this->order)([[$product, 30]]);
    $order = ($this->order)([[$product, 30]], [], false);

    expect(Selling::credit($this->customer->uuid, 30000, 'SGD', $order->uuid)['over'])->toBe(10000)->and(fn () => Selling::place($order))->toThrow(RuntimeException::class, 'credit limit');
    session(['user' => ($this->user)('No Rights')]);
    SalesApprovals::askCredit($order, 'Good payer');
    expect(fn () => SalesApprovals::decide($order, true))->toThrow(RuntimeException::class, 'permission');
    // whoever has the permission decides, also about what they asked for themselves
    allow('approve sales-order', session('user'));
    SalesApprovals::decide($order, true);
    expect(Selling::place($order->fresh())->status)->toBe('pending');
});

test('allocation: the lot that expires first goes first, short ones are passed over, and each row is one hold', function () {
    $product = ($this->product)(['is_perishable' => true]);
    $late    = ($this->stock)($product, 50, ['expiry_date_at' => now()->addDays(300), 'lot_number' => 'LATE']);
    $first   = ($this->stock)($product, 10, ['expiry_date_at' => now()->addDays(90), 'lot_number' => 'FIRST']);
    $soon    = ($this->stock)($product, 10, ['expiry_date_at' => now()->addDays(20), 'lot_number' => 'SOON']);
    $order   = ($this->order)([[$product, 24]]);
    $plan    = OrderAllocation::plan($order);
    $rows    = collect($plan['lines'][0]['rows'])->keyBy('lot');

    expect($plan['to_hold'])->toBe(24)->and($rows['FIRST']['take'])->toBe(10)->and($rows['FIRST']['why'])->toBe('first')->and($rows['LATE']['take'])->toBe(14)->and($rows['LATE']['why'])->toBe('next')->and($rows['SOON']['take'])->toBe(0)->and($rows['SOON']['why'])->toBe('skipped');
    expect(InventoryReservation::where('sales_order_uuid', $order->uuid)->count())->toBe(0);

    $done  = OrderAllocation::allocate($order, ['expected' => 24]);
    $holds = InventoryReservation::where('sales_order_uuid', $order->uuid)->get();
    expect($done['held'])->toBe(24)->and($holds)->toHaveCount(2)->and($holds->pluck('type')->unique()->all())->toBe(['hard'])->and($holds->pluck('expires_at')->filter()->all())->toBe([])->and($holds->pluck('sales_order_item_uuid')->unique()->all())->toBe([$order->items->first()->uuid]);
    expect($first->fresh()->available_quantity)->toBe(0)->and($late->fresh()->reserved_quantity)->toBe(14)->and($late->fresh()->quantity)->toBe(50)->and($soon->fresh()->reserved_quantity)->toBe(0);
    expect(StockTransaction::where('meta->sales_order_uuid', $order->uuid)->where('transaction_type', 'reserved')->count())->toBe(2)->and(SalesDocument::show($order)['status'])->toBe('ready');
});

test('allocation: older orders keep their share unless told otherwise, and stale numbers are refused', function () {
    $product = ($this->product)();
    ($this->stock)($product, 20);
    $older = ($this->order)([[$product, 15]]);
    $order = ($this->order)([[$product, 10]]);
    $order->timestamps = false;
    $order->forceFill(['created_at' => now()->addMinute()])->saveQuietly();

    $kept = OrderAllocation::plan($order);
    expect($kept['to_hold'])->toBe(5)->and($kept['short'])->toBe(5)->and(OrderAllocation::plan($order, ['respect_earlier' => false])['to_hold'])->toBe(10);
    expect(fn () => OrderAllocation::allocate($order, ['expected' => 10]))->toThrow(StaleOrder::class);
    OrderAllocation::allocate($order, ['respect_earlier' => false]);
    expect(OrderAllocation::forCompany($this->company)->firstWhere('uuid', $older->uuid)['short'])->toBe(5);
});

test('allocation: by hand the totals, the customer’s days and free stock are checked', function () {
    CustomerTerm::create(['company_uuid' => $this->company, 'customer_uuid' => $this->customer->uuid, 'min_shelf_days' => 90]);
    $product = ($this->product)(['is_perishable' => true]);
    $short   = ($this->stock)($product, 30, ['expiry_date_at' => now()->addDays(60), 'lot_number' => 'RC11']);
    $good    = ($this->stock)($product, 30, ['expiry_date_at' => now()->addDays(200), 'lot_number' => 'RC12']);
    $order   = ($this->order)([[$product, 24]]);
    $line    = $order->items->first()->uuid;
    $by      = fn ($takes) => ['rule' => 'hand', 'takes' => [$line => $takes]];

    $plan = OrderAllocation::plan($order, $by([$short->uuid => 12, $good->uuid => 12]));
    expect($plan['issues'])->toHaveCount(1)->and($plan['issues'][0]['message'])->toBe('RC11 is below the customer’s 90 days.')->and(fn () => OrderAllocation::allocate($order, $by([$short->uuid => 12, $good->uuid => 12])))->toThrow(RuntimeException::class, 'RC11');
    expect(OrderAllocation::plan($order, $by([$good->uuid => 25]))['issues'][0]['kind'])->toBe('over');
    expect(OrderAllocation::allocate($order, $by([$good->uuid => 24]))['held'])->toBe(24)->and($good->fresh()->available_quantity)->toBe(6);
});

test('allocation: allocating again lets its own holds go first, and a soft hold of somebody else gives way', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 20);
    $order   = ($this->order)([[$product, 12]]);
    OrderAllocation::allocate($order);
    Holds::hold(['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->here->uuid, 'quantity' => 8, 'type' => 'soft', 'expires_at' => now()->addDay()]);
    expect(OrderAllocation::allocate($order, ['again' => true])['held'])->toBe(12)->and($row->fresh()->reserved_quantity)->toBe(20);

    $next = ($this->order)([[$product, 5]]);
    expect(OrderAllocation::plan($next)['to_hold'])->toBe(5)->and(OrderAllocation::allocate($next)['held'])->toBe(5)->and($row->fresh()->reserved_quantity)->toBe(20)->and($row->fresh()->available_quantity)->toBe(0);
});

test('short lines: the rule on the order decides, or the line waits undecided', function () {
    $product = ($this->product)();
    ($this->stock)($product, 4);
    $ask = ($this->order)([[$product, 10]], ['short_rule' => 'ask']);
    expect(OrderAllocation::allocate($ask))->toMatchArray(['held' => 4, 'short' => 6, 'decided' => 0]);
    $shown = SalesDocument::show($ask);
    expect($shown['status'])->toBe('part_allocated')->and($shown['next'])->toMatchArray(['do' => 'decide', 'units' => 6])->and(Backorders::rows()->first()['decision'])->toBeNull();

    Backorders::decide($ask, $ask->items->first(), ['kind' => 'partial']);
    expect(SalesDocument::show($ask)['next'])->toMatchArray(['do' => 'pick', 'units' => 4]);

    $cancel = ($this->order)([[$product, 3]], ['short_rule' => 'cancel']);
    OrderAllocation::allocate($cancel);
    expect($cancel->fresh()->status)->toBe('cancelled');
});

test('short lines: a substitute is offered at the same price, and answering the link holds it', function () {
    $product = ($this->product)(['name' => 'Panel']);
    $other   = ($this->product)(['name' => 'Panel wide', 'sale_price' => 4000]);
    $row     = ($this->stock)($other, 20);
    $order   = ($this->order)([[$product, 16, 3800]]);
    $line    = $order->items->first();
    Backorders::decide($order, $line, ['kind' => 'substitute', 'product_uuid' => $other->uuid, 'ask' => true]);

    Mail::assertSent(PurchaseOrderMail::class, fn ($mail) => $mail->hasTo('jason@ace.test') && str_contains($mail->link['url'], 'sales-substitutes/'));
    $offer = SalesOrderItem::where('sales_order_uuid', $order->uuid)->first();
    expect($offer->product_uuid)->toBe($other->uuid)->and((float) $offer->unit_price)->toBe(3800.0)->and((float) $order->fresh()->total)->toBe(60800.0)->and($row->fresh()->reserved_quantity)->toBe(0)->and(json_encode(SalesDocument::show($order)))->not->toContain($offer->decision['substitute']['token']);

    $token = $offer->decision['substitute']['token'];
    $page  = app(SalesPublicController::class);
    expect($page->show($token)->getContent())->toContain('Panel wide')->and($page->answer(selling(['answer' => 'yes']), $token)->getContent())->toContain('Thank you')->and($row->fresh()->reserved_quantity)->toBe(16)->and($page->show($token)->getStatusCode())->toBe(404);
});

test('short lines: an offer nobody answers goes back to waiting for what was ordered', function () {
    $product = ($this->product)();
    $other   = ($this->product)();
    ($this->stock)($other, 20);
    $order = ($this->order)([[$product, 16]]);
    $line  = $order->items->first();
    Backorders::decide($order, $line, ['kind' => 'substitute', 'product_uuid' => $other->uuid, 'ask' => true]);
    $this->travel(3)->days();
    Backorders::expire();

    $items = SalesOrderItem::where('sales_order_uuid', $order->uuid)->get();
    expect($items)->toHaveCount(1)->and($items->first()->uuid)->toBe($line->uuid)->and((int) $items->first()->quantity)->toBe(16)->and($items->first()->decision['kind'])->toBe('partial');
});

test('short lines: units at another warehouse are held there, moved by a transfer and held again here', function () {
    $product = ($this->product)();
    $away    = ($this->stock)($product, 18, ['warehouse_uuid' => $this->there->uuid]);
    $order   = ($this->order)([[$product, 14]]);
    Backorders::decide($order, $order->items->first(), ['kind' => 'transfer', 'warehouse_uuid' => $this->there->uuid]);
    expect($away->fresh()->reserved_quantity)->toBe(14)->and(SalesDocument::show($order)['units']['to_transfer'])->toBe(14)->and(SalesDocument::show($order)['next']['do'])->toBe('transfer');

    $made     = Backorders::transfer($order);
    $transfer = StockTransfer::where('uuid', $made[0]['uuid'])->first();
    expect($made)->toHaveCount(1)->and($made[0]['units'])->toBe(14)->and($transfer->status)->toBe('pending')->and($away->fresh()->reserved_quantity)->toBe(14)->and(SalesDocument::show($order)['next'])->toMatchArray(['do' => 'await_transfer', 'number' => $transfer->transfer_number]);
    // the provider, which does not boot in these tests, tells Backorders when a transfer changes
    Backorders::arrived(Transfers::approve($transfer));
    $entry = OrderAllocation::forCompany($this->company)->first();
    expect($away->fresh()->reserved_quantity)->toBe(14)->and($entry['short'])->toBe(0)->and($entry['held'])->toBe(0)->and($entry['lines'][0]['moving'])->toBe(14)->and(SalesDocument::show($order)['next']['do'])->toBe('await_transfer');
    $transfer = $transfer->fresh();

    ($this->stock)($product, 14);
    $transfer->update(['status' => 'completed']);
    Backorders::arrived($transfer);
    expect(InventoryReservation::where('sales_order_uuid', $order->uuid)->where('status', 'active')->where('warehouse_uuid', $this->here->uuid)->sum('quantity'))->toEqual(14);
});

test('reserving: up to the limit by anyone who allocates, over it only with permission to approve', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 300);
    $order   = ($this->order)([[$product, 106]]);
    $line    = $order->items->first()->uuid;
    $made    = SalesApprovals::reserve($order, ['lines' => [$line => 50], 'hours' => 48]);
    $hold    = InventoryReservation::where('number', $made['numbers'][0])->first();
    expect($hold->type)->toBe('soft')->and($hold->expires_at)->not->toBeNull()->and($hold->sales_order_item_uuid)->toBe($line)->and($row->fresh()->available_quantity)->toBe(250);

    $asked = SalesApprovals::reserve($order, ['lines' => [$line => 56], 'hours' => 48, 'ask' => true]);
    expect($asked['asked']['units'])->toBe(56)->and($row->fresh()->available_quantity)->toBe(250);
    SalesApprovals::decide($order, true);
    expect($row->fresh()->available_quantity)->toBe(194);

    // a firm allocation takes over the units this order reserved
    expect(OrderAllocation::allocate($order)['held'])->toBe(106)->and($row->fresh()->reserved_quantity)->toBe(106);
    session(['user' => ($this->user)('No Rights')]);
    expect(fn () => SalesApprovals::reserve($order, ['lines' => [$line => 1]]))->toThrow(RuntimeException::class, 'permission');
});

test('editing: lowering a line releases what it no longer needs, and a review writes nothing', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 80);
    $order   = ($this->order)([[$product, 80]]);
    OrderAllocation::allocate($order);
    $order  = $order->fresh();
    $lines  = [['uuid' => $order->items->first()->uuid, 'product_uuid' => $product->uuid, 'quantity' => 60, 'unit_price' => 1000]];
    $review = Selling::review($order, ['lines' => $lines]);
    expect($review['units'])->toBe(20)->and($review['after'])->toBe(60000)->and($row->fresh()->reserved_quantity)->toBe(80);

    Selling::save($order, ['lines' => $lines]);
    expect($row->fresh()->reserved_quantity)->toBe(60)->and(fn () => Selling::save($order, ['warehouse_uuid' => $this->there->uuid]))->toThrow(RuntimeException::class, 'locked while stock is held');
});

test('cancelling: part of a picked order puts units back, releases the rest and keeps the figures right', function () {
    $product = ($this->product)();
    $row     = ($this->stock)($product, 80);
    $order   = ($this->order)([[$product, 80]]);
    OrderAllocation::allocate($order);
    $hold = InventoryReservation::where('sales_order_uuid', $order->uuid)->first();
    $list = PickList::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->here->uuid, 'sales_order_uuid' => $order->uuid, 'type' => 'discrete', 'status' => 'in_progress']);
    PickListItem::create(['company_uuid' => $this->company, 'pick_list_uuid' => $list->uuid, 'product_uuid' => $product->uuid, 'inventory_uuid' => $row->uuid, 'sales_order_item_uuid' => $order->items->first()->uuid, 'quantity_requested' => 80, 'quantity_picked' => 8, 'status' => 'pending', 'meta' => ['reservation_uuid' => $hold->uuid]]);

    $line = $order->items->first()->uuid;
    $look = SalesCancelling::preview($order, ['units' => [$line => 20], 'reason' => 'x']);
    expect($look['units'])->toBe(20)->and($row->fresh()->reserved_quantity)->toBe(80)->and((int) SalesOrderItem::find($order->items->first()->uuid)?->quantity ?: 80)->toBe(80);

    $done = SalesCancelling::cancel($order, ['units' => [$line => 20], 'reason' => 'Customer reduced the order']);
    expect($done['put_backs'])->toHaveCount(1)->and($done['put_backs'][0]['units'])->toBe(8)->and(array_sum(array_column($done['released'], 'units')))->toBe(12)->and($done['before'])->toBe(80000)->and($done['after'])->toBe(60000)->and($row->fresh()->reserved_quantity)->toBe(68);

    SalesCancelling::putBack($order, $done['put_backs'][0]['id']);
    expect($row->fresh()->reserved_quantity)->toBe(60)->and(SalesDocument::show($order)['units'])->toMatchArray(['ordered' => 60, 'cancelled' => 20, 'allocated' => 60]);

    session(['user' => ($this->user)('No Rights')]);
    expect(fn () => SalesCancelling::cancel($order, ['reason' => 'x']))->toThrow(RuntimeException::class, 'permission');
});

test('shipping: cancelled units are not shipped, and drafts and orders on hold are refused', function () {
    $product = ($this->product)();
    ($this->stock)($product, 30);
    $order = ($this->order)([[$product, 10]]);
    $line  = $order->items->first()->uuid;
    SalesCancelling::cancel($order, ['units' => [$line => 4], 'reason' => 'x']);
    Selling::hold($order->fresh(), 'Address check');
    $ship = fn () => app(SalesOrderController::class)->fulfill(selling(['items' => [['uuid' => $line, 'quantity_fulfilled' => 10]]]), $order->uuid);
    expect($ship()->getStatusCode())->toBe(422)->and(SalesDocument::show($order)['status'])->toBe('on_hold');
    Selling::resume($order->fresh());
    $ship();
    expect((int) SalesOrderItem::where('uuid', $line)->value('quantity_fulfilled'))->toBe(6)->and($order->fresh()->status)->toBe('fulfilled');
});

test('the list: views, counts, rows and the short lines agree', function () {
    $product = ($this->product)();
    ($this->stock)($product, 10);
    $ready = ($this->order)([[$product, 10]]);
    OrderAllocation::allocate($ready);
    $none = ($this->order)([[$product, 5]]);
    ($this->order)([[$product, 1]], [], false);
    $api    = app(SellingController::class);
    $counts = $api->counts(selling([], 'GET'))->getData(true);
    expect($counts)->toMatchArray(['all' => 3, 'ready' => 1, 'backordered' => 1, 'to_allocate' => 0, 'short_lines' => 1]);
    $rows = $api->index(selling(['view' => 'backordered'], 'GET'))->getData(true);
    expect($rows['data'])->toHaveCount(1)->and($rows['data'][0])->toMatchArray(['number' => $none->order_number, 'status' => 'backordered', 'short' => 5])->and($api->index(selling(['query' => 'Ace'], 'GET'))->getData(true)['meta']['total'])->toBe(3);
});

test('emails: the confirmation goes to the contact with the order attached', function () {
    $product = ($this->product)();
    $order   = ($this->order)([[$product, 2]]);
    expect(SalesMail::confirm($order))->toBe('jason@ace.test')->and($order->fresh()->confirmed_to)->toBe('jason@ace.test');
    Mail::assertSent(PurchaseOrderMail::class, fn ($mail) => count($mail->files) === 1 && str_starts_with($mail->files[0]['content'], '%PDF'));
    expect(collect(SalesTimeline::events($order))->pluck('action')->all())->toContain('Created', 'Placed', 'Emailed');
});

test('extensions: an order from elsewhere carries its channel, what is locked and its own events', function () {
    Extensions::add(Extensions::SALES_CHANNELS, 'shop', ['label' => 'Shop', 'icon' => 'cart']);
    Extensions::add(Extensions::SALES_LOCKS, 'shop', fn ($order) => $order->channel === 'shop' ? [['field' => 'customer_uuid', 'why' => 'The shop keeps the customer.']] : []);
    Extensions::add(Extensions::SALES_DOCUMENT, 'shop', fn ($order) => ['ref' => $order->channel_reference]);
    Extensions::add(Extensions::SALES_ROWS, 'shop', fn ($order) => ['paid' => true]);
    Extensions::add(Extensions::SALES_VIEWS, 'shop', fn ($query) => $query->where('pallet_sales_orders.channel', 'shop'));
    Extensions::add(Extensions::SALES_TIMELINE, 'shop', fn ($order) => [['kind' => 'shop', 'label' => 'Shop', 'id' => 'a', 'action' => 'Paid', 'at' => now()->addMinute()->toIso8601String()]]);
    $product = ($this->product)();
    $order   = ($this->order)([[$product, 2]], ['channel' => 'shop', 'channel_reference' => 'ST-1']);
    ($this->order)([[$product, 2]]);
    $shown   = json_decode(json_encode(SalesDocument::show($order)), true);

    expect($shown['channel'])->toMatchArray(['key' => 'shop', 'label' => 'Shop', 'reference' => 'ST-1'])->and($shown['ext']['shop']['ref'])->toBe('ST-1')->and($shown['locked'][0]['field'])->toBe('customer_uuid')->and(SalesTimeline::events($order)[0]['action'])->toBe('Paid');
    expect(fn () => Selling::save($order, ['customer_uuid' => null]))->toThrow(RuntimeException::class, 'The shop keeps');
    $rows = app(SellingController::class)->index(selling(['view' => 'shop'], 'GET'))->getData(true)['data'];
    expect($rows)->toHaveCount(1)->and($rows[0]['ext']['shop']['paid'])->toBeTrue();
});

test('editing: a line that was cancelled stays on the record when the order is saved without it', function () {
    $stays = ($this->product)();
    $goes  = ($this->product)();
    ($this->stock)($stays, 10);
    ($this->stock)($goes, 10);
    $order = ($this->order)([[$stays, 4], [$goes, 6]]);
    OrderAllocation::allocate($order);
    $lines = $order->fresh()->items->keyBy('product_uuid');
    SalesCancelling::cancel($order, ['units' => [$lines[$goes->uuid]->uuid => 6], 'reason' => 'Customer reduced the order']);

    $keep = ['uuid' => $lines[$stays->uuid]->uuid, 'product_uuid' => $stays->uuid, 'quantity' => 3, 'unit_price' => 1000];
    expect(Selling::review($order->fresh(), ['lines' => [$keep]])['changes'])->toHaveCount(1);
    Selling::save($order->fresh(), ['lines' => [$keep]]);

    expect(SalesDocument::show($order->fresh())['units'])->toMatchArray(['ordered' => 3, 'cancelled' => 6])->and(SalesOrderItem::where('sales_order_uuid', $order->uuid)->count())->toBe(2);
    $hold = InventoryReservation::where('sales_order_uuid', $order->uuid)->where('product_uuid', $goes->uuid)->first();
    expect(StockTransaction::where('transaction_type', 'released')->where('product_uuid', $goes->uuid)->first()->meta['available_after'] ?? null)->toBe(10)->and($hold->status)->toBe('released');
});

test('the list filters by how the delivery stands, and the manifest lists what is packed', function () {
    $product = ($this->product)();
    ($this->stock)($product, 50);
    $make = function (?array $shipment) use ($product) {
        $order = ($this->order)([[$product, 2]]);
        $shipment && Shipment::create($shipment + ['company_uuid' => $this->company, 'number' => 'SHP-' . Str::random(5), 'sales_order_uuid' => $order->uuid, 'status' => 'shipped', 'posted_at' => now()]);

        return $order->uuid;
    };
    $none  = $make(null);
    $there = $make(['method' => 'carrier', 'delivered_at' => now()]);
    $road  = $make(['method' => 'own_fleet']);
    $post  = $make(['method' => 'carrier']);
    $by    = fn (string $state) => SalesDocument::filter(SalesDocument::rows(), ['delivery_state' => $state])->pluck('pallet_sales_orders.uuid')->all();
    expect($by('none'))->toBe([$none])->and($by('delivered'))->toBe([$there])->and($by('out_for_delivery'))->toBe([$road])->and($by('in_transit'))->toBe([$post])->and($by('failed'))->toBe([]);

    $rows  = SalesDocument::listed(SalesDocument::rows()->where('pallet_sales_orders.uuid', $none)->get(), SalesDocument::state());
    $paper = SalesDocument::manifest($rows);
    expect($paper['orders'])->toBe(1)->and($paper['title'])->toBe('Selling DC')->and($paper['houses']['Selling DC'][0])->toMatchArray(['customer' => 'Ace Test Fixtures', 'to' => '1 Test Road, Singapore'])
        ->and(substr(SalesMail::print('sales-manifest-pdf', ['manifest' => $paper]), 0, 4))->toBe('%PDF')
        ->and((new SellingController())->manifest(new Request())->getStatusCode())->toBe(422);
});
