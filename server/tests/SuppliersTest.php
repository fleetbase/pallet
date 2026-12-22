<?php

use Fleetbase\Pallet\Http\Controllers\SupplierDocumentController;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseOrderItem;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\Receiving;
use Fleetbase\Pallet\Support\ReceivingSheet;
use Fleetbase\Pallet\Support\SupplierPrices;
use Fleetbase\Pallet\Support\Suppliers;
use Fleetbase\Pallet\Support\SupplierScore;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/*
 * Who Pallet buys from: the list and its figures, terms and status, what each one sells and for
 * how much, a price list from a file, and how well they deliver.
 */
beforeEach(function () {
    peopleTables();
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Buying DC', 'code' => 'S' . Str::random(6), 'status' => 'active']);
    $this->steel     = Suppliers::save(null, ['name' => 'Pacific Steel Supply Pte Ltd', 'code' => 'PSS-1', 'email' => 'orders@pacificsteel.test', 'contact_name' => 'Daniel Tan', 'country' => 'SG', 'terms' => ['currency' => 'SGD', 'payment_terms' => 'Net 30', 'lead_time_days' => '7']]);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Part ' . Str::random(4), 'sku' => 'SU-' . Str::random(8)]);
    $this->order     = function (array $lines, array $more = []) {
        $order = PurchaseOrder::create($more + ['company_uuid' => $this->company, 'supplier_uuid' => $this->steel->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'currency' => 'SGD', 'status' => 'sent', 'order_number' => 'PO-' . Str::random(6)]);
        foreach ($lines as [$product, $units, $cost]) {
            PurchaseOrderItem::create(['company_uuid' => $this->company, 'purchase_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'quantity_received' => 0, 'unit_cost' => $cost, 'unit_price' => $cost, 'status' => 'pending']);
        }

        return $order->fresh();
    };
    $this->row  = fn () => Suppliers::rows()->firstWhere('uuid', $this->steel->uuid);
    $this->file = fn (string $text) => UploadedFile::fake()->createWithContent('list.csv', $text);
});

test('a new supplier keeps its terms and its ordering contact gets the orders', function () {
    $doc = Suppliers::show($this->steel->fresh());

    expect($this->steel->public_id)->toStartWith('supplier_')
        ->and($doc['code'])->toBe('PSS-1')->and($doc['status'])->toBe('active')->and($doc['currency'])->toBe('SGD')
        ->and($doc['terms'])->toMatchArray(['payment_terms' => 'Net 30', 'lead_time_days' => 7])
        ->and($doc['contacts'][0])->toMatchArray(['name' => 'Daniel Tan', 'email' => 'orders@pacificsteel.test', 'gets_pos' => true]);
});

test('what was typed wrong is said per field', function () {
    $issues = Suppliers::issues(['name' => ' ', 'email' => 'nobody', 'code' => 'PSS-1', 'terms' => ['lead_time_days' => '-1', 'currency' => 'S$']]);

    expect(array_keys($issues))->toEqualCanonicalizing(['name', 'email', 'code', 'lead_time_days', 'currency'])
        ->and(Suppliers::issues(['code' => 'PSS-1'], $this->steel))->toBe([]);
});

test('a near duplicate is found by name, tax number and email domain', function () {
    $this->steel->update(['business_id' => '2011-2233 4K']);
    $why = fn (array $data) => Suppliers::alike($data)[0]['why'] ?? null;

    expect($why(['name' => 'Pacific Steel Supplies']))->toBe('name')
        ->and($why(['name' => 'Other', 'tax_number' => '201122334k']))->toBe('tax_number')
        ->and($why(['name' => 'Other', 'email' => 'ar@pacificsteel.test']))->toBe('email')
        ->and($why(['name' => 'Nordic Fasteners AB', 'email' => 'x@gmail.com']))->toBeNull()
        ->and(Suppliers::alike(['name' => 'Pacific Steel Supply'], $this->steel->uuid))->toBe([]);
});

test('the list counts open, late and preferred, in views and filters', function () {
    $part = ($this->product)(['supplier_uuid' => $this->steel->uuid]);
    ($this->order)([[$part, 10, 250]], ['expected_delivery_at' => now()->subDays(3)]);
    ($this->order)([[$part, 4, 250]], ['expected_delivery_at' => now()->addDays(3)]);
    ($this->order)([[$part, 4, 250]], ['status' => 'draft']);
    ($this->order)([[$part, 4, 250]], ['status' => 'cancelled']);
    $other = Suppliers::save(null, ['name' => 'Orchard Office', 'status' => 'prospective']);
    $row   = ($this->row)();
    $rows  = Suppliers::rows();

    expect($row['open_orders'])->toBe(2)->and($row['late_orders'])->toBe(1)->and($row['open_value'])->toBe([['currency' => 'SGD', 'value' => 3500.0]])->and($row['preferred'])->toBe(1)
        ->and(Suppliers::view($rows, 'late')->pluck('uuid')->all())->toBe([$this->steel->uuid])
        ->and(Suppliers::view($rows, 'prospective')->pluck('uuid')->all())->toBe([$other->uuid])
        ->and(Suppliers::narrow($rows, ['query' => mb_strtolower($part->sku)])->count())->toBe(1)
        ->and(Suppliers::narrow($rows, ['country' => 'SG'])->count())->toBe(1);

    $answer = (new SupplierDocumentController())->table(new Request(['view' => 'all', 'sort' => '-open_value']))->getData(true);
    expect($answer['data'][0]['uuid'])->toBe($this->steel->uuid)->and($answer['meta']['total'])->toBe(2)->and($answer['meta']['active'])->toBe(1);
});

test('a supplier with open orders is not archived, and one on hold keeps its reason', function () {
    $order = ($this->order)([[($this->product)(), 1, 100]]);

    expect(fn () => Suppliers::setStatus($this->steel, 'archived'))->toThrow(RuntimeException::class, 'open order');
    Suppliers::setStatus($this->steel, 'on_hold', 'Late three times');
    expect($this->steel->fresh()->status)->toBe('on_hold')->and(data_get($this->steel->fresh()->meta, 'hold_reason'))->toBe('Late three times')->and(Suppliers::terms($this->steel->fresh())['payment_terms'])->toBe('Net 30');

    $order->update(['status' => 'cancelled']);
    Suppliers::setStatus($this->steel->fresh(), 'archived');
    expect(($this->row)()['status'])->toBe('archived');
});

test('nothing goes out to a prospective supplier', function () {
    Suppliers::setStatus($this->steel, 'prospective');
    $order = ($this->order)([[($this->product)(), 1, 100]], ['status' => 'draft']);

    expect(fn () => $order->update(['status' => 'approved']))->toThrow(RuntimeException::class, 'prospective');
    Suppliers::setStatus($this->steel->fresh(), 'active');
    $order->fresh()->update(['status' => 'approved']);
    expect($order->fresh()->status)->toBe('approved');
});

test('changing terms says what changed and leaves the rest', function () {
    Suppliers::save($this->steel->fresh(), ['terms' => ['payment_terms' => 'Net 45', 'lead_time_days' => 10]]);
    $doc  = Suppliers::show($this->steel->fresh());
    $last = collect(Suppliers::activity($this->steel->fresh()))->firstWhere('action', 'Changed');

    expect($doc['terms'])->toMatchArray(['currency' => 'SGD', 'payment_terms' => 'Net 45', 'lead_time_days' => 10])
        ->and($last['before'])->toEqual(['payment_terms' => 'Net 30', 'lead_time_days' => 7])->and($last['after'])->toEqual(['payment_terms' => 'Net 45', 'lead_time_days' => 10]);
});

test('on time is counted per delivery against the date of its order', function () {
    $part = ($this->product)();
    foreach ([1, -2] as $days) {
        $order = ($this->order)([[$part, 10, 100]], ['expected_delivery_at' => now()->addDays($days), 'sent_at' => now()->subDays(6)]);
        Receiving::post($order, ['lines' => [['item' => $order->items->first()->uuid, 'quantity' => 10]]]);
    }
    $score = SupplierScore::of($this->steel);

    expect($score['deliveries'])->toBe(2)->and($score['on_time'])->toBe(50)->and($score['fill'])->toBe(100)->and($score['lead']['average'])->toBe(6.0)
        ->and(($this->row)()['on_time'])->toBe(50)
        ->and(SupplierScore::spend($this->steel))->toBe([['currency' => 'SGD', 'value' => 2000.0]]);

    $tab = SupplierScore::performance($this->steel);
    expect($tab['months'])->toHaveCount(12)->and(end($tab['months'])['deliveries'])->toBe(2)->and($tab['rows'])->toHaveCount(2);
});

test('price breaks have to fall, and the price follows the quantity', function () {
    $part = ($this->product)();
    expect(fn () => SupplierPrices::write($this->steel, $part, ['price' => 215, 'breaks' => [['from' => 500, 'price' => 220]]]))->toThrow(RuntimeException::class, 'not lower');

    $row = SupplierPrices::write($this->steel, $part, ['price' => 215, 'moq' => 100, 'breaks' => [['from' => 1000, 'price' => 198], ['from' => 500, 'price' => 205]]])->fresh();
    expect($row->priceFor(100))->toBe(215.0)->and($row->priceFor(500))->toBe(205.0)->and($row->priceFor(2500))->toBe(198.0)
        ->and($row->is_preferred)->toBeTrue()->and($part->fresh()->supplier_uuid)->toBe($this->steel->uuid);
});

test('a price list is compared first and applied as shown', function () {
    $bracket = ($this->product)(['name' => 'Bracket']);
    $lock    = ($this->product)(['name' => 'Lock', 'sku' => 'BSL-02']);
    SupplierPrices::write($this->steel, $bracket, ['supplier_sku' => 'PSS-BR-450', 'price' => 215, 'moq' => 100, 'pack_size' => 50, 'pack_name' => 'Case']);
    $set    = SupplierPrices::start($this->steel, ($this->file)("Item Code,Description,UOM,Unit Price,Min Qty\nPSS-BR-450,Bracket 450,CS50,2.05,100\nPSS-BR-450,Bracket 450,CS50,1.98,500\nBSL-02,Lock,BG50,4.60,50\nPSS-ZZ-990,Nobody,EA,12.00,1\n"));
    $review = SupplierPrices::review($this->steel, $set);

    expect(collect($review['columns'])->pluck('field')->all())->toBe(['supplier_sku', null, 'pack', 'price', 'moq'])
        ->and($review['counts'])->toMatchArray(['changed' => 1, 'new' => 1, 'unmatched' => 1])
        ->and($review['changes'][0])->toMatchArray(['field' => 'price', 'now' => 215.0, 'new' => 205.0, 'percent' => -4.7])
        ->and(ProductSupplier::where('product_uuid', $bracket->uuid)->value('unit_cost') + 0)->toEqual(215)
        ->and(fn () => SupplierPrices::apply($this->steel, $set))->toThrow(RuntimeException::class, 'Choose a product');

    SupplierPrices::adjust($set, ['name' => '2026-H2', 'valid_to' => now()->addMonth()->format('Y-m-d')]);
    $done = SupplierPrices::apply($this->steel, $set->fresh(), true);
    $row  = ProductSupplier::where('product_uuid', $bracket->uuid)->first();
    expect($done)->toMatchArray(['products' => 2, 'skipped' => 1])
        ->and((float) $row->unit_cost)->toBe(205.0)->and((float) $row->previous_cost)->toBe(215.0)->and($row->breaks())->toBe([['from' => 500, 'price' => 198.0]])->and($row->price_list)->toBe('2026-H2')
        ->and(ProductSupplier::where('product_uuid', $lock->uuid)->first()->pack_size)->toBe(50)
        ->and(data_get($this->steel->fresh()->meta, 'price_columns.Unit Price'))->toBe('price')
        ->and(SupplierPrices::lists($this->steel, SupplierPrices::products($this->steel))['history'])->toHaveCount(1);

    // a receipt at another cost leaves the list alone, and its cost takes over when the list ends
    ProductSupplier::costReceived($bracket, $this->steel->uuid, 210, 'SGD');
    expect((float) $row->fresh()->unit_cost)->toBe(205.0);
    $row->fresh()->update(['valid_to' => now()->subDay()]);
    SupplierPrices::rollOver($this->steel->uuid);
    expect((float) $row->fresh()->unit_cost)->toBe(210.0)->and($row->fresh()->price_list)->toBeNull();
});

test('a list that starts later waits until its day', function () {
    $part = ($this->product)(['sku' => 'LATER-1']);
    SupplierPrices::write($this->steel, $part, ['price' => 100]);
    $set = SupplierPrices::start($this->steel, ($this->file)("SKU,Price\nLATER-1,1.20\n"));
    SupplierPrices::adjust($set, ['valid_from' => now()->addDays(10)->format('Y-m-d'), 'name' => 'Next']);
    SupplierPrices::apply($this->steel, $set->fresh());
    $one = fn () => SupplierPrices::products($this->steel)->first();
    expect($one()['price'])->toBe(100.0)->and($one()['next'])->toMatchArray(['name' => 'Next', 'price' => 120.0]);

    $this->travel(11)->days();
    expect($one()['price'])->toBe(120.0)->and($one()['next'])->toBeNull()->and($one()['price_list'])->toBe('Next');
});

test('a supplier is preferred for exactly the products chosen', function () {
    [$a, $b] = [($this->product)(['supplier_uuid' => $this->steel->uuid]), ($this->product)()];
    $other   = Suppliers::save(null, ['name' => 'Nordic Fasteners']);
    SupplierPrices::write($this->steel, $a, ['price' => 5]);
    SupplierPrices::write($other, $b, ['price' => 6]);
    SupplierPrices::write($this->steel, $b, ['price' => 5]);
    Suppliers::save($this->steel->fresh(), ['preferred' => [$b->uuid]]);

    expect($a->fresh()->supplier_uuid)->toBeNull()->and($b->fresh()->supplier_uuid)->toBe($this->steel->uuid)
        ->and(ProductSupplier::where('product_uuid', $b->uuid)->where('is_preferred', true)->count())->toBe(1);
});

test('an open order without a supplier is offered to the one that sells everything on it', function () {
    [$a, $b] = [($this->product)(), ($this->product)()];
    SupplierPrices::write($this->steel, $a, ['price' => 5]);
    $fits  = ($this->order)([[$a, 1, 5]], ['supplier_uuid' => null]);
    $mixed = ($this->order)([[$a, 1, 5], [$b, 1, 5]], ['supplier_uuid' => null]);

    expect(Suppliers::unassigned($this->steel)->pluck('uuid')->all())->toBe([$fits->uuid])
        ->and(fn () => Suppliers::assign($this->steel, [$mixed->uuid]))->toThrow(RuntimeException::class);
    Suppliers::assign($this->steel, [$fits->uuid]);
    expect($fits->fresh()->supplier_uuid)->toBe($this->steel->uuid)->and($fits->fresh()->status)->toBe('sent');
    $answer = (new SupplierDocumentController())->orders(new Request(['view' => 'open']), $this->steel->uuid)->getData(true);
    expect($answer['counts']['open'])->toBe(1)->and($answer['unassigned']['orders'])->toBe([]);
});

test('the first deliveries of a new supplier are checked when its terms say so', function () {
    $part  = ($this->product)();
    $order = ($this->order)([[$part, 2, 100]]);
    expect(Receiving::needsCheck($order, $part))->toBeFalse();

    Suppliers::save($this->steel->fresh(), ['terms' => ['qc_first' => true, 'must_confirm' => true]]);
    $order = $order->fresh();
    $sheet = ReceivingSheet::show($order);
    expect($sheet['lines'][0]['needs_check'])->toBeTrue()->and($sheet['notes'])->toBe(['first_deliveries', 'not_confirmed']);

    foreach (range(1, 3) as $time) {
        $next = ($this->order)([[$part, 2, 100]]);
        Receiving::post($next, ['lines' => [['item' => $next->items->first()->uuid, 'quantity' => 2]]]);
    }
    expect(Receiving::needsCheck($order->fresh(), $part))->toBeFalse();
});

test('suppliers come in from a spreadsheet, known ones are changed', function () {
    $answer = fn (bool $apply) => Fleetbase\Pallet\Support\SupplierImport::run(($this->file)("Name,Code,Country,Currency,Lead time,Min order\nPacific Steel,PSS-1,SG,SGD,9,500\nKanto Packaging,KP-014,JP,JPY,10,5000\nBad,B-1,SG,SGD,soon,\n"), $apply);
    expect($answer(false)['counts'])->toBe(['new' => 1, 'changed' => 1, 'problem' => 1])->and(Supplier::where('company_uuid', $this->company)->count())->toBe(1);

    $answer(true);
    expect(Suppliers::terms($this->steel->fresh()))->toMatchArray(['lead_time_days' => 9, 'min_order' => 50000.0, 'payment_terms' => 'Net 30'])
        ->and(Suppliers::terms(Supplier::where('internal_id', 'KP-014')->where('company_uuid', $this->company)->first()))->toMatchArray(['min_order' => 5000.0, 'currency' => 'JPY']);
});

test('what is owed comes from whoever keeps the books', function () {
    expect(Suppliers::show($this->steel->fresh())['payables'])->toMatchArray(['books' => null]);
    Extensions::add(Extensions::SUPPLIER_PAYABLES, 'books', fn ($supplier) => [['owed' => 412000, 'overdue' => 0, 'currency' => PalletSettings::currency(), 'url' => null]]);
    expect(Suppliers::show($this->steel->fresh())['payables']['books']['owed'])->toBe(412000);
    Extensions::forget(Extensions::SUPPLIER_PAYABLES);
});
