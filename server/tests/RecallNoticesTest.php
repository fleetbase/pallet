<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Pallet\Http\Controllers\LotController;
use Fleetbase\Pallet\Http\Middleware\RequirePermission;
use Fleetbase\Pallet\Mail\PurchaseOrderMail;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\Batch;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Lots;
use Fleetbase\Pallet\Support\Recalls;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
 * Recall notices: the customers a lot's trace finds are written to, one email each, and the lot
 * keeps who was told, when and what failed. Nothing leaves this test: the mailer is a fake.
 */
beforeEach(function () {
    Mail::fake();
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    DB::table('companies')->insert(['uuid' => $this->company, 'name' => 'Recall Test Co', 'created_at' => now()]);
    $this->house   = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Recall DC', 'code' => 'R' . Str::random(6), 'status' => 'active']);
    $this->product = Product::create(['company_uuid' => $this->company, 'name' => 'Oat Bar', 'sku' => 'OB-' . Str::random(6)]);
    $this->batch   = Batch::create(['company_uuid' => $this->company, 'product_uuid' => $this->product->uuid, 'batch_number' => 'OB-2291', 'quantity' => 100]);
    $this->row     = Inventory::create(['company_uuid' => $this->company, 'product_uuid' => $this->product->uuid, 'warehouse_uuid' => $this->house->uuid, 'batch_uuid' => $this->batch->uuid, 'lot_number' => 'OB-2291', 'quantity' => 100, 'status' => 'active']);
    $this->person  = fn (string $name, ?string $email) => Contact::create(['company_uuid' => $this->company, 'name' => $name, 'email' => $email, 'type' => 'customer']);
    // an order that took units of the lot
    $this->shipped = function (?Contact $customer, int $units, array $more = []) {
        $order = SalesOrder::create($more + ['company_uuid' => $this->company, 'customer_uuid' => $customer?->uuid, 'warehouse_uuid' => $this->house->uuid, 'order_number' => 'SO-' . Str::upper(Str::random(5)), 'status' => 'fulfilled']);
        $this->row->refresh()->deduct($units, 'fulfilled', ['sales_order_uuid' => $order->uuid]);

        return $order;
    };
    $this->ask = function (array $input = []) {
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    };
    $this->why = fn ($response) => implode(' ', (array) ($response->getData(true)['errors'] ?? $response->getData(true)['error'] ?? []));
});

test('the customers a trace finds are listed with their units, one line for each address', function () {
    $ace  = ($this->person)('Ace Grocers', 'Buyer@Ace.test');
    $bolt = ($this->person)('Bolt Market', null);
    $one  = ($this->shipped)($ace, 12);
    $two  = ($this->shipped)($ace, 8);
    ($this->shipped)($bolt, 5);
    $own  = ($this->shipped)(($this->person)('Cora Foods', null), 3, ['contact' => ['name' => 'Cora', 'email' => 'cora@foods.test']]);
    $said = (new LotController())->trace($this->batch->public_id)->getData(true)['recall'];
    expect(collect($said['recipients'])->keyBy('email')->map(fn ($to) => [$to['name'], $to['units'], count($to['orders'])])->all())->toBe(['buyer@ace.test' => ['Ace Grocers', 20, 2], 'cora@foods.test' => ['Cora Foods', 3, 1]]);
    expect($said['without_email'])->toHaveCount(1)->and($said['without_email'][0])->toMatchArray(['name' => 'Bolt Market', 'units' => 5])->and($said['is_on'])->toBeFalse()->and($said['notices'])->toBe([]);
    expect($said['draft']['subject'])->toBe('Recall of Oat Bar, lot OB-2291')->and($said['draft']['message'])->toContain('{units}');
    // what one of them would get, without sending anything
    $seen = (new LotController())->notify(($this->ask)(['emails' => ['buyer@ace.test'], 'subject' => $said['draft']['subject'], 'message' => $said['draft']['message'], 'dry_run' => true]), $this->batch->public_id)->getData(true);
    expect($seen['previews'][0]['text'])->toContain('Hello Ace Grocers,')->toContain('that 20 of it went to you')->toContain($one->order_number)->toContain($two->order_number)->toContain('Regards, Recall Test Co');
    Mail::assertNothingSent();
});

test('a recall that is on is sent once to each customer, kept on the lot and in its trail', function () {
    ($this->shipped)(($this->person)('Ace Grocers', 'buyer@ace.test'), 12);
    ($this->shipped)(($this->person)('Dune Deli', 'dune@deli.test'), 4);
    $asked = new LotController();
    $send  = fn (array $more = []) => $asked->notify(($this->ask)($more + ['emails' => ['buyer@ace.test', 'dune@deli.test', 'stranger@else.test'], 'subject' => 'Recall of {product}, lot {lot}', 'message' => "Hello {name}, {units} units of lot {lot} went to you.\nRegards, {company}"]), $this->batch->public_id);
    // not before the recall has started
    expect(($this->why)($send()))->toContain('Start the recall first');
    Mail::assertNothingSent();
    Lots::status($this->batch, 'recalled', 'Supplier notice 44');
    expect($send(['emails' => []])->getStatusCode())->toBe(422)->and($send(['subject' => ' '])->getStatusCode())->toBe(422);

    $said = $send()->getData(true);
    expect($said['sent'])->toBe(['buyer@ace.test', 'dune@deli.test'])->and($said['failed'])->toBe([])->and($said['skipped'])->toBe([]);
    // only the customers of the trace: an address that is not one of them gets nothing
    Mail::assertSent(PurchaseOrderMail::class, 2);
    Mail::assertSent(PurchaseOrderMail::class, fn ($mail) => $mail->hasTo('buyer@ace.test') && $mail->title === 'Recall of Oat Bar, lot OB-2291' && str_contains($mail->text, 'Hello Ace Grocers, 12 units of lot OB-2291') && str_contains($mail->text, 'Recall Test Co'));
    Mail::assertNotSent(PurchaseOrderMail::class, fn ($mail) => $mail->hasTo('stranger@else.test'));
    $kept = collect($said['recall']['recipients'])->keyBy('email');
    expect($kept['buyer@ace.test']['told_at'])->not->toBeNull()->and($said['recall']['notices'])->toHaveCount(2)->and($said['recall']['notices'][0])->toMatchArray(['status' => 'sent', 'units' => 4]);
    expect(Audit::where('auditable_uuid', $this->batch->uuid)->where('type', 'recall_notice')->first()->meta)->toMatchArray(['sent' => 2, 'failed' => 0, 'to' => ['buyer@ace.test', 'dune@deli.test']]);
    expect(collect($asked->show($this->batch->public_id)->getData(true)['trail'])->pluck('type')->all())->toContain('recall_notice');

    // again without asking: nobody is written to twice
    $said = $send()->getData(true);
    expect($said['sent'])->toBe([])->and($said['skipped'])->toBe(['buyer@ace.test', 'dune@deli.test']);
    Mail::assertSent(PurchaseOrderMail::class, 2);
    // asked for: one of them, again
    $said = $send(['emails' => ['dune@deli.test'], 'again' => true])->getData(true);
    expect($said['sent'])->toBe(['dune@deli.test'])->and(collect($said['recall']['notices'])->where('email', 'dune@deli.test'))->toHaveCount(2)->and($said['recall']['notices'][0]['again'])->toBeTrue();
    Mail::assertSent(PurchaseOrderMail::class, 3);
});

test('an email that does not go out is kept as failed with why, and can be sent again without asking twice', function () {
    ($this->shipped)(($this->person)('Ace Grocers', 'buyer@ace.test'), 12);
    ($this->shipped)(($this->person)('Dune Deli', 'dune@deli.test'), 4);
    Lots::status($this->batch, 'recalled', 'Supplier notice 44');
    Mail::shouldReceive('to')->once()->with('buyer@ace.test')->andReturn(new class {
        public function send($mail): void
        {
        }
    });
    Mail::shouldReceive('to')->once()->with('dune@deli.test')->andThrow(new RuntimeException('Connection to the mail server timed out'));
    $told = Recalls::send($this->batch, ['buyer@ace.test', 'dune@deli.test'], 'Recall', 'Hello {name}');
    expect($told['sent'])->toBe(['buyer@ace.test'])->and($told['failed'])->toBe(['dune@deli.test']);
    $state = Recalls::state($this->batch->refresh());
    $dune  = collect($state['recipients'])->firstWhere('email', 'dune@deli.test');
    expect($dune['told_at'])->toBeNull()->and($dune['failed'])->toContain('timed out')->and(collect($state['notices'])->firstWhere('email', 'dune@deli.test')['status'])->toBe('failed');
    // the one that failed goes again without "again"; the one that arrived is left alone
    Mail::shouldReceive('to')->once()->with('dune@deli.test')->andReturn(new class {
        public function send($mail): void
        {
        }
    });
    $told = Recalls::send($this->batch->refresh(), ['buyer@ace.test', 'dune@deli.test'], 'Recall', 'Hello {name}');
    expect($told['sent'])->toBe(['dune@deli.test'])->and($told['skipped'])->toBe(['buyer@ace.test'])->and(collect(Recalls::state($this->batch->refresh())['recipients'])->firstWhere('email', 'dune@deli.test')['failed'])->toBeNull();
});

test('a lot released and recalled again starts over, and writing to customers needs the right to recall', function () {
    ($this->shipped)(($this->person)('Ace Grocers', 'buyer@ace.test'), 12);
    Lots::status($this->batch, 'recalled', 'First');
    Recalls::send($this->batch, ['buyer@ace.test'], 'Recall', 'Hello {name}');
    $this->travel(2)->seconds();
    Lots::status($this->batch->refresh(), 'released', null);
    $this->travel(2)->seconds();
    Lots::status($this->batch->refresh(), 'recalled', 'Second');
    $state = Recalls::state($this->batch->refresh());
    expect($state['notices'])->toHaveCount(0)->and($state['recipients'][0]['told_at'])->toBeNull();
    expect(Recalls::send($this->batch, ['buyer@ace.test'], 'Recall', 'Hello {name}')['sent'])->toBe(['buyer@ace.test']);
    Mail::assertSent(PurchaseOrderMail::class, 2);

    expect(RequirePermission::needed('POST', 'lots/batch_1/recall-notices'))->toBe('recall batch')->and(RequirePermission::needed('POST', 'lots/batch_1/recall-notices', true))->toBe('view batch')->and(RequirePermission::needed('GET', 'lots/batch_1/recall-notices'))->toBe('view batch');
    $user = (string) Str::uuid();
    DB::table('users')->insert(['uuid' => $user, 'public_id' => 'user_' . Str::random(10), 'company_uuid' => $this->company, 'name' => 'Picker', 'email' => 'picker@pallet.test', 'created_at' => now()]);
    DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $user, 'status' => 'active', 'created_at' => now()]);
    allow('recall batch');
    session(['user' => $user]);
    expect(Recalls::state($this->batch->refresh())['refusal'])->toContain('permission to recall lots')->and(fn () => Recalls::send($this->batch, ['buyer@ace.test'], 'Recall', 'Hello', true))->toThrow(RuntimeException::class);
    allow('recall batch', $user);
    expect(Recalls::send($this->batch->refresh(), ['buyer@ace.test'], 'Recall', 'Hello', true)['sent'])->toBe(['buyer@ace.test']);
    // answers come back to whoever sent it
    Mail::assertSent(PurchaseOrderMail::class, fn ($mail) => $mail->answerTo === 'picker@pallet.test');
});
