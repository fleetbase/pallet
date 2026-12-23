<?php

use Fleetbase\Pallet\Http\Controllers\PurchaseOrderController;
use Fleetbase\Pallet\Http\Controllers\PurchasePublicController;
use Fleetbase\Pallet\Http\Controllers\PurchasingController;
use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\Supplier;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\PurchaseApprovals;
use Fleetbase\Pallet\Support\PurchaseDocument;
use Fleetbase\Pallet\Support\PurchaseMail;
use Fleetbase\Pallet\Support\PurchaseReorder;
use Fleetbase\Pallet\Support\PurchaseTimeline;
use Fleetbase\Pallet\Support\Purchasing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Buying: drafts and their figures, approval by rules, sending and what happens when it does
 * not go out, the supplier's answer, revisions, and orders made from low stock.
 */
beforeEach(function () {
    Mail::fake();
    Notification::fake();
    app()->register(Barryvdh\DomPDF\ServiceProvider::class);
    // what the test database does not carry of the host's people and roles
    peopleTables();
    Schema::hasTable('comments') || Schema::create('comments', function ($table) {
        $table->increments('id');
        foreach (['uuid', 'public_id', 'company_uuid', 'author_uuid', 'parent_comment_uuid', 'subject_uuid', 'subject_type', 'content', 'tags', 'meta', '_key'] as $column) {
            $table->text($column)->nullable();
        }
        $table->timestamps();
        $table->softDeletes();
    });
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $person = function (string $name) {
        $uuid = (string) Str::uuid();
        DB::table('users')->insert(['uuid' => $uuid, 'public_id' => 'user_' . Str::random(10), 'company_uuid' => $this->company, 'name' => $name, 'email' => Str::slug($name) . Str::random(5) . '@pallet.test', 'created_at' => now()]);
        $link = (string) Str::uuid();
        DB::table('company_users')->insert(['uuid' => $link, 'company_uuid' => $this->company, 'user_uuid' => $uuid, 'status' => 'active', 'created_at' => now()]);

        return $uuid;
    };
    $this->buyer     = $person('Rina Buyer');
    $this->manager   = $person('Mei Manager');
    $this->finance   = $person('Priya Finance');
    allow('approve purchase-order', $this->manager, $this->finance);
    foreach (['update', 'receive', 'close', 'cancel'] as $action) {
        allow("{$action} purchase-order", $this->buyer);
    }
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Buying DC', 'code' => 'B' . Str::random(6), 'manager_uuid' => $this->manager, 'status' => 'active']);
    $this->supplier  = Supplier::create(['company_uuid' => $this->company, 'name' => 'Steel Test Supply', 'email' => 'orders@steel.test', 'meta' => ['terms' => ['currency' => 'USD', 'payment_terms' => 'Net 30', 'lead_time_days' => 7, 'tax' => 'GST 9%'], 'contacts' => [['name' => 'Dan Test', 'email' => 'dan@steel.test', 'gets_pos' => true]]]]);
    $this->product   = fn (array $more = []) => Product::create($more + ['company_uuid' => $this->company, 'name' => 'Bracket ' . Str::random(4), 'sku' => 'PB-' . Str::random(8)]);
    $this->draft     = function (array $lines, array $more = []) {
        return Purchasing::save(null, $more + ['supplier_uuid' => $this->supplier->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'currency' => 'USD', 'expected_at' => now()->addWeek()->format('Y-m-d'), 'lines' => $lines]);
    };
    // the first order with a supplier always waits; most of these are about the total
    PalletSettings::save(['purchasing' => ['approval' => ['rules' => array_slice(PurchaseApprovals::RULES, 0, 2)]]]);
    $this->as = fn (string $who) => session(['user' => $this->{$who}]);
});

function buying(array $input = [], string $method = 'POST'): Request
{
    $request = Request::create('/', $method, $input);
    $request->setLaravelSession(app('session.store'));

    return $request;
}

test('purchasing: an order adds up to what the board says, discount, tax and charges included', function () {
    $line   = fn ($units, $cost, $discount = 0) => ['quantity' => $units, 'unit_cost' => $cost, 'discount' => $discount, 'tax_name' => 'GST 9%', 'tax_rate' => 9];
    $totals = Purchasing::totals([$line(200, 215, 5), $line(60, 1420), $line(40, 2250), $line(1000, 18), $line(48, 640), $line(5, 11800)], [['label' => 'Freight', 'amount' => 12000]]);

    expect($totals['units'])->toBe(1353)->and($totals['lines'])->toBe(325920)->and($totals['discounts'])->toBe(2150)->and($totals['tax'])->toBe(29139)->and($totals['total'])->toBe(364909);
});

test('purchasing: a draft is numbered in order, keeps its lines in order and is rewritten whole', function () {
    ($this->as)('buyer');
    [$a, $b] = [($this->product)(), ($this->product)()];
    $order   = ($this->draft)([['product_uuid' => $a->uuid, 'quantity' => 10, 'unit_cost' => 500], ['product_uuid' => $b->uuid, 'quantity' => 2, 'unit_cost' => null]]);
    $second  = ($this->draft)([]);
    $prefix  = 'PO-' . now()->format('ym') . '-';

    expect($order->order_number)->toBe("{$prefix}0001")->and($second->order_number)->toBe("{$prefix}0002")->and($order->status)->toBe('draft')->and((float) $order->total)->toBe(5000.0)->and($order->assigned_to_uuid)->toBe($this->buyer);

    $first = $order->items->firstWhere('product_uuid', $a->uuid);
    $again = Purchasing::save($order, ['lines' => [['product_uuid' => $b->uuid, 'quantity' => 3, 'unit_cost' => 100, 'discount' => 50], ['uuid' => $first->uuid, 'product_uuid' => $a->uuid, 'quantity' => 1, 'unit_cost' => 500]]]);
    $shown = PurchaseDocument::show($again);

    expect(array_column($shown['lines'], 'product_uuid'))->toBe([$b->uuid, $a->uuid])->and($shown['lines'][1]['uuid'])->toBe($first->uuid)->and($shown['totals']['total'])->toBe(650)->and($shown['status'])->toBe('draft');
});

test('purchasing: only a missing quantity, cost or header field stops a submit', function () {
    ($this->as)('buyer');
    $order = ($this->draft)([['product_uuid' => ($this->product)(['name' => 'No cost'])->uuid, 'quantity' => 0, 'unit_cost' => null]], ['expected_at' => null]);

    expect(PurchaseApprovals::problems($order))->toBe(['Say when it is expected.', 'No cost needs a quantity.', 'No cost needs a unit cost.'])
        ->and(fn () => PurchaseApprovals::submit($order))->toThrow(RuntimeException::class);

    $this->supplier->update(['status' => 'on_hold']);
    $ready = ($this->draft)([['product_uuid' => ($this->product)()->uuid, 'quantity' => 1, 'unit_cost' => 5]]);
    expect(implode(' ', PurchaseApprovals::problems($ready)))->toContain('on hold');
});

test('purchasing: under the limit submitting approves, over it anyone with the permission can, whoever raised it', function () {
    ($this->as)('buyer');
    $line  = fn ($units) => [['product_uuid' => ($this->product)()->uuid, 'quantity' => $units, 'unit_cost' => 1000]];
    $small = PurchaseApprovals::submit(($this->draft)($line(100)));
    expect($small->status)->toBe('approved');

    $order = PurchaseApprovals::submit(($this->draft)($line(101)), ['message' => 'Soon please']);
    $shown = PurchaseDocument::show($order);
    expect($order->status)->toBe('awaiting_approval')->and($shown['approval']['waits_for']['name'])->toBe('Mei Manager')->and($shown['approval']['cannot_decide'])->toContain('do not have permission to approve purchase orders')->and($shown['next'])->toBe(['do' => 'approve', 'who' => 'Mei Manager'])
        ->and($shown['checks'])->toHaveCount(1)->and(fn () => PurchaseApprovals::approve($order))->toThrow(RuntimeException::class)
        ->and(fn () => Purchasing::save($order, ['currency' => 'SGD']))->toThrow(RuntimeException::class);

    // asked was Mei; anybody who may can answer, and managing the warehouse gives nobody the right
    $this->warehouse->update(['manager_uuid' => $this->buyer]);
    expect(fn () => PurchaseApprovals::approve($order))->toThrow(RuntimeException::class, 'do not have permission');
    ($this->as)('finance');
    expect(PurchaseApprovals::approve($order, 'Fine')->status)->toBe('approved');

    // their own order too
    $own = PurchaseApprovals::submit(($this->draft)($line(200)));
    expect(PurchaseApprovals::approve($own)->status)->toBe('approved');
});

test('purchasing: rejecting needs a reason and a comment, and the order can be submitted again', function () {
    ($this->as)('buyer');
    $order = PurchaseApprovals::submit(($this->draft)([['product_uuid' => ($this->product)()->uuid, 'quantity' => 1001, 'unit_cost' => 1000]]));
    expect(PurchaseApproval::where('purchase_order_uuid', $order->uuid)->pluck('status')->all())->toBe(['waiting']);

    ($this->as)('manager');
    expect(fn () => PurchaseApprovals::reject($order, ['reason' => 'quantity', 'comment' => '']))->toThrow(RuntimeException::class);
    $order = PurchaseApprovals::reject($order, ['reason' => 'quantity', 'comment' => 'Too many', 'lines' => [$order->items[0]->uuid => 'Order 500']]);
    $shown = PurchaseDocument::show($order);
    expect($order->status)->toBe('draft')->and($shown['badges'])->toBe(['rejected'])->and($shown['lines'][0]['approver_note'])->toBe('Order 500')->and($shown['approval']['steps'][0]['comment'])->toBe('Too many');

    ($this->as)('buyer');
    expect(PurchaseApprovals::steps(PurchaseApprovals::submit($order))->pluck('status')->all())->toBe(['waiting']);
});

test('purchasing: rules by warehouse, first orders, currencies without a rate, and a request that runs out', function () {
    expect(PurchaseApprovals::match(['total' => 100, 'currency' => 'EUR'])['steps'])->toHaveCount(1);
    PalletSettings::save(['purchasing' => ['approval' => ['rates' => [['currency' => 'eur', 'rate' => 1.1]], 'rules' => [['kind' => 'total', 'from' => null, 'to' => 1000, 'approval' => false], ['kind' => 'total', 'from' => null, 'to' => null, 'warehouse_uuid' => $this->warehouse->uuid, 'approval' => true], ['kind' => 'first', 'approval' => true], ['kind' => 'total', 'from' => 5, 'to' => 1, 'approval' => true]]]]]);
    expect(PurchaseApprovals::rules())->toHaveCount(3)
        ->and(PurchaseApprovals::match(['total' => 100, 'currency' => 'EUR'])['steps'])->toBe([])
        ->and(PurchaseApprovals::match(['total' => 100, 'currency' => 'USD', 'warehouse_uuid' => $this->warehouse->uuid])['steps'])->toBe([['rule' => 'total:0:']])
        ->and(PurchaseApprovals::match(['total' => 100, 'currency' => 'USD', 'is_first' => true])['steps'])->toHaveCount(1)
        ->and(PurchaseApprovals::isFirst($this->supplier->uuid))->toBeTrue();

    ($this->as)('buyer');
    $order = PurchaseApprovals::submit(($this->draft)([['product_uuid' => ($this->product)()->uuid, 'quantity' => 1, 'unit_cost' => 10]]));
    expect($order->status)->toBe('awaiting_approval');
    PurchaseApproval::where('purchase_order_uuid', $order->uuid)->update(['expires_at' => now()->subHour()]);
    PurchaseApprovals::expire();
    expect($order->fresh()->status)->toBe('draft');
});

test('purchasing: raising an approved order by more than the share asks again, a small rise does not', function () {
    ($this->as)('buyer');
    $product = ($this->product)();
    $order   = PurchaseApprovals::submit(($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 50, 'unit_cost' => 1000]]));
    $line    = fn ($units) => ['lines' => [['uuid' => $order->items[0]->uuid, 'product_uuid' => $product->uuid, 'quantity' => $units, 'unit_cost' => 1000]]];

    expect(Purchasing::save($order, $line(52))->status)->toBe('approved')->and(Purchasing::save($order, $line(60))->status)->toBe('draft');
});

test('purchasing: sending emails the PDF and a confirm link, and a failure leaves the order approved and says why', function () {
    ($this->as)('buyer');
    $order = PurchaseApprovals::submit(($this->draft)([['product_uuid' => ($this->product)()->uuid, 'quantity' => 5, 'unit_cost' => 215]]));
    $start = PurchaseMail::draft($order);
    expect($start['to'])->toBe('dan@steel.test')->and($start['message'])->toContain('Hi Dan')->and(fn () => PurchaseMail::send($order, ['to' => 'nobody']))->toThrow(RuntimeException::class);

    $sent = PurchaseMail::send($order, ['to' => $start['to'], 'subject' => $start['subject'], 'message' => $start['message'], 'ask_confirm' => true]);
    Mail::assertSent(PurchaseOrderMail::class, fn ($mail) => $mail->hasTo('dan@steel.test') && str_starts_with($mail->files[0]['content'], '%PDF') && str_contains($mail->link['url'], '/purchase-confirmations/'));
    expect($sent->status)->toBe('sent')->and($sent->sent_to)->toBe('dan@steel.test')->and(PurchaseDocument::show($sent)['counts']['revisions'])->toBe(1);

    Mail::shouldReceive('to')->andThrow(new RuntimeException('550 mailbox not found'));
    $other = PurchaseMail::send(PurchaseApprovals::submit(($this->draft)([['product_uuid' => ($this->product)()->uuid, 'quantity' => 1, 'unit_cost' => 1]])), ['to' => 'gone@steel.test', 'subject' => 'x', 'message' => 'y']);
    expect($other->status)->toBe('approved')->and($other->send_error)->toContain('550')->and(PurchaseDocument::show($other)['badges'])->toBe(['send_failed']);
});

test('purchasing: the supplier confirms through the link once, and can say how many come later', function () {
    ($this->as)('buyer');
    $order                = PurchaseMail::markSent(PurchaseApprovals::submit(($this->draft)([['product_uuid' => ($this->product)()->uuid, 'quantity' => 5, 'unit_cost' => 100]])));
    $order->confirm_token = Str::random(48);
    $order->save();
    $page = new PurchasePublicController();

    session(['user' => null, 'company' => null]);
    expect($page->order(Str::random(48))->getStatusCode())->toBe(404)->and($page->order($order->confirm_token)->getContent())->toContain($order->order_number)
        ->and($page->confirm(buying(['reference' => '']), $order->confirm_token)->getStatusCode())->toBe(422)->and(session('company'))->toBeNull();
    $line = $order->items[0]->uuid;
    $page->confirm(buying(['reference' => 'SO-1', 'expected_at' => now()->addDays(3)->format('Y-m-d'), 'quantity' => [$line => 4], 'date' => [$line => now()->addDays(20)->format('Y-m-d')]]), $order->confirm_token);
    session(['company' => $this->company]);

    $shown = PurchaseDocument::show($order->fresh());
    expect($shown['status'])->toBe('confirmed')->and($shown['supplier_reference'])->toBe('SO-1')->and($shown['lines'][0]['confirmed']['quantity'])->toBe(4)->and($shown['next']['do'])->toBe('receive')
        ->and(collect(PurchaseTimeline::events($order))->where('is_supplier', true)->pluck('action')->all())->toBe(['Confirmed', 'Opened']);
});

test('purchasing: a revision keeps the old version, asks again over the share, and goes back when it is rejected', function () {
    ($this->as)('buyer');
    [$a, $b, $c] = [($this->product)(['name' => 'Panel']), ($this->product)(['name' => 'Bolt']), ($this->product)(['name' => 'Lock'])];
    $order       = PurchaseMail::markSent(PurchaseApprovals::submit(($this->draft)([['product_uuid' => $a->uuid, 'quantity' => 10, 'unit_cost' => 1000], ['product_uuid' => $b->uuid, 'quantity' => 100, 'unit_cost' => 10]])));
    (new PurchaseOrderController())->receive(buying(['items' => [['uuid' => $order->items->firstWhere('product_uuid', $a->uuid)->uuid, 'quantity_received' => 4]]]), $order->uuid);
    $order = $order->fresh();
    $line  = $order->items->firstWhere('product_uuid', $a->uuid)->uuid;
    $next  = fn ($units) => ['lines' => [['uuid' => $line, 'product_uuid' => $a->uuid, 'quantity' => $units, 'unit_cost' => 1000], ['product_uuid' => $c->uuid, 'quantity' => 5, 'unit_cost' => 380]], 'note' => 'More panels', 'read_at' => $order->updated_at->toIso8601String()];

    expect(fn () => Purchasing::review($order, $next(3)))->toThrow(RuntimeException::class, 'already received');
    $review = Purchasing::review($order, $next(20));
    expect(array_column($review['changes'], 'field'))->toBe(['quantity', 'removed', 'added'])->and($review['changes'][0]['value'])->toBe(10000)->and($review['needs_approval'])->toBeTrue()->and(PurchaseOrder::where('uuid', $order->uuid)->first()->items)->toHaveCount(2);

    // these rules let small totals through, so a manager has to be asked for this to wait
    PalletSettings::save(['purchasing' => ['approval' => ['rules' => [['kind' => 'total', 'from' => null, 'to' => null, 'approval' => true]]]]]);
    $made = Purchasing::revise($order, $next(20))['order'];
    expect($made->revision)->toBe(2)->and($made->revision_state)->toBe('awaiting')->and($made->status)->toBe('partial')->and(PurchaseMail::refusal($made))->toContain('waiting for approval');

    ($this->as)('manager');
    $back = PurchaseApprovals::reject($made, ['reason' => 'budget', 'comment' => 'Not now']);
    expect($back->revision)->toBe(1)->and($back->status)->toBe('partial')->and($back->items->sortBy('position')->pluck('quantity')->all())->toBe([10, 100])->and((int) $back->items->firstWhere('uuid', $line)->quantity_received)->toBe(4);

    ($this->as)('buyer');
    $made = Purchasing::revise($back, ['read_at' => null] + $next(20))['order'];
    ($this->as)('manager');
    $made = PurchaseApprovals::approve($made);
    $made->forceFill(['confirm_token' => Str::random(48)])->save();
    $seen = (new PurchasePublicController())->order($made->confirm_token)->getContent();
    expect($seen)->toContain('is being changed')->and($seen)->not->toContain('Panel');
    $rows = PurchaseTimeline::revisions($made);
    expect($made->revision)->toBe(3)->and($made->revision_state)->toBe('to_send')->and(array_column($rows, 'status'))->toBe(['approved', 'rejected', 'sent'])
        ->and(PurchaseDocument::paper($made)['supersedes'])->toMatchArray(['revision' => 1, 'note' => 'More panels'])->and(PurchaseMail::markSent($made)->revision_state)->toBeNull();
});

test('purchasing: saving over somebody else’s change is refused with 409', function () {
    ($this->as)('buyer');
    $product = ($this->product)();
    $order   = ($this->draft)([['product_uuid' => $product->uuid, 'quantity' => 1, 'unit_cost' => 1]]);
    $answer  = (new PurchasingController())->update(buying(['order' => ['read_at' => now()->subMinute()->toIso8601String(), 'supplier_note' => 'Dock 2']], 'PUT'), $order->uuid);

    expect($answer->getStatusCode())->toBe(409)->and($order->fresh()->supplier_note)->toBeNull();
});

test('purchasing: low stock becomes one draft per supplier and warehouse, with minimums and lead time', function () {
    ($this->as)('buyer');
    $low  = ($this->product)(['reorder_point' => 40, 'reorder_quantity' => 60, 'unit_cost' => 200]);
    $kit  = ($this->product)(['reorder_point' => 5, 'is_kit' => true]);
    ProductSupplier::create(['company_uuid' => $this->company, 'product_uuid' => $low->uuid, 'supplier_uuid' => $this->supplier->uuid, 'supplier_sku' => 'ST-1', 'min_order_quantity' => 100, 'unit_cost' => 210, 'currency' => 'USD', 'lead_time_days' => 9, 'is_preferred' => true]);
    foreach ([$low, $kit] as $product) {
        Inventory::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => 3, 'available_quantity' => 3, 'reserved_quantity' => 0, 'status' => 'active']);
    }
    $rows = collect(PurchaseReorder::lines())->keyBy(fn ($row) => $row['product']['product_uuid']);
    expect($rows[$low->uuid]['suggested'])->toBe(100)->and($rows[$low->uuid]['supplier']['name'])->toBe('Steel Test Supply')->and($rows[$kit->uuid]['is_kit'])->toBeTrue()->and($rows[$kit->uuid]['supplier'])->toBeNull()
        ->and(PurchaseReorder::suggest(40, 18, 0, 10, null))->toBe(23)->and(PurchaseReorder::suggest(40, 18, 50, 0, 100))->toBe(0);

    $pick = fn ($product, $units) => ['product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'supplier_uuid' => $this->supplier->uuid, 'quantity' => $units];
    $made = PurchaseReorder::create([$pick($low, 100), $pick($kit, 2)]);
    expect($made)->toHaveCount(1)->and($made[0]->source)->toBe('low_stock')->and($made[0]->payment_terms)->toBe('Net 30')->and((float) $made[0]->total)->toBe(22890.0)->and($made[0]->items[0]->supplier_sku)->toBe('ST-1')->and($made[0]->expected_delivery_at->format('Y-m-d'))->toBe(now()->addDays(9)->format('Y-m-d'));
});

test('purchasing: the views count each order where it belongs, old orders included', function () {
    ($this->as)('buyer');
    $line = [['product_uuid' => ($this->product)()->uuid, 'quantity' => 5, 'unit_cost' => 100]];
    ($this->draft)($line);
    PurchaseOrder::create(['company_uuid' => $this->company, 'status' => 'pending']);
    $late = PurchaseMail::markSent(PurchaseApprovals::submit(($this->draft)($line)));
    Purchasing::moveExpected($late, now()->subDays(4)->format('Y-m-d'));
    PurchaseApprovals::submit(($this->draft)($line));

    $page   = new PurchasingController();
    $counts = json_decode($page->counts(buying([], 'GET'))->getContent(), true);
    expect($counts)->toMatchArray(['drafts' => 2, 'to_send' => 1, 'awaiting_receipt' => 1, 'overdue' => 1, 'all' => 4, 'to_approve' => 0]);
    $row = json_decode($page->index(buying(['view' => 'overdue'], 'GET'))->getContent(), true);
    expect($row['data'][0])->toMatchArray(['status' => 'sent', 'badges' => ['late'], 'next' => ['do' => 'chase', 'days' => 4]])->and($row['meta']['outstanding'])->toBe(5);
    expect(json_decode($page->index(buying(['query' => 'Steel Test'], 'GET'))->getContent(), true)['meta']['total'])->toBe(3);
});

test('purchasing: a copy starts as a draft without what happened to the first, and a draft can be thrown away', function () {
    ($this->as)('buyer');
    $order = PurchaseMail::markSent(PurchaseApprovals::submit(($this->draft)([['product_uuid' => ($this->product)()->uuid, 'quantity' => 5, 'unit_cost' => 100]], ['charges' => [['label' => 'Freight', 'amount' => 50]]])));
    $copy  = Purchasing::duplicate($order);

    expect($copy->status)->toBe('draft')->and($copy->sent_at)->toBeNull()->and((float) $copy->total)->toBe(550.0)->and($copy->order_number)->not->toBe($order->order_number)->and($copy->items[0]->uuid)->not->toBe($order->items[0]->uuid)
        ->and(fn () => Purchasing::discard($order))->toThrow(RuntimeException::class);
    Purchasing::discard($copy);
    expect(PurchaseOrder::where('uuid', $copy->uuid)->first())->toBeNull();
});

test('purchasing: an order made the old way is a draft, so no approval is skipped', function () {
    ($this->as)('buyer');
    (new PurchaseOrderController())->createRecord(buying(['purchase_order' => ['supplier_uuid' => $this->supplier->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'status' => 'pending', 'currency' => 'USD', 'items' => [['product_uuid' => ($this->product)()->uuid, 'quantity' => 7, 'unit_cost' => 300]]]]));
    $order = PurchaseOrder::where('company_uuid', $this->company)->first();

    expect($order->status)->toBe('draft')->and((float) $order->total)->toBe(2100.0);
});

test('purchasing: without the permission nobody can be asked, and an administrator always has it', function () {
    DB::table('model_has_permissions')->delete();
    ($this->as)('buyer');
    $line = [['product_uuid' => ($this->product)()->uuid, 'quantity' => 100, 'unit_cost' => 2000]];
    expect(fn () => PurchaseApprovals::submit(($this->draft)($line)))->toThrow(RuntimeException::class, 'Nobody here has permission');

    DB::table('users')->where('uuid', $this->buyer)->update(['type' => 'admin']);
    expect(PurchaseApprovals::people()->pluck('uuid')->all())->toBe([$this->buyer])
        ->and(PurchaseApprovals::approve(PurchaseApprovals::submit(($this->draft)($line)))->status)->toBe('approved');
});

test('purchasing: an order takes the supplier’s currency, else the one Pallet uses, and a cancelled order left nobody asked', function () {
    ($this->as)('buyer');
    $line  = [['product_uuid' => ($this->product)()->uuid, 'quantity' => 100, 'unit_cost' => 2000]];
    $plain = Supplier::create(['company_uuid' => $this->company, 'name' => 'No Terms Supply']);
    expect(($this->draft)($line, ['currency' => null])->currency)->toBe('USD')->and(($this->draft)($line, ['currency' => null, 'supplier_uuid' => $plain->uuid])->currency)->toBe(PalletSettings::currency());

    $order = PurchaseApprovals::submit(($this->draft)($line));
    (new PurchaseOrderController())->cancel(buying(['reason' => 'Not needed']), $order->uuid);
    expect($order->fresh()->status)->toBe('awaiting_approval');
    PurchaseApprovals::withdraw($order->fresh());
    (new PurchaseOrderController())->cancel(buying(['reason' => 'Not needed']), $order->uuid);
    expect($order->fresh()->status)->toBe('cancelled')->and(PurchaseApprovals::current($order))->toBeNull();
});
