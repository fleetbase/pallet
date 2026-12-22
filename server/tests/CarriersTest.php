<?php

use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\Carriers;
use Fleetbase\Carriers\Tracking;
use Fleetbase\Carriers\TrackingEvent;
use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\Carriers\WebhookRequest;
use Fleetbase\Models\CarrierAccount;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CarrierDocument;
use Fleetbase\Pallet\Models\CarrierEvent;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\CarrierAccounts;
use Fleetbase\Pallet\Support\CarrierShipping;
use Fleetbase\Pallet\Support\CarrierTracking;
use Fleetbase\Pallet\Support\Extensions;
use Fleetbase\Pallet\Support\Packing;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\Picking;
use Fleetbase\Pallet\Support\SalesReturns;
use Fleetbase\Pallet\Support\Shipping;
use Fleetbase\Pallet\Tests\Carriers\FakeCourier;
use Fleetbase\Pallet\Tests\Carriers\FakeParcelCarrier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/*
 * Carriers that extensions bring. Pallet has none of its own, so these tests bring two that exist only here: a parcel
 * carrier (labels and tracking numbers) and a courier (a driver, no label). Neither calls anybody.
 */
beforeEach(function () {
    Mail::fake();
    Notification::fake();
    peopleTables();
    // account keys are encrypted with the application's key, which the test application does not come with
    config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
    Carriers::forget();
    Extensions::forget();
    CarrierAccounts::flush();
    FakeParcelCarrier::reset();
    $this->company = (string) Str::uuid();
    $this->user    = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $place = (string) Str::uuid();
    DB::table('places')->insert(['uuid' => $place, 'company_uuid' => $this->company, 'name' => 'Ship DC', 'street1' => '1 Dock Road', 'city' => 'Singapore', 'postal_code' => '608838', 'country' => 'SG', 'created_at' => now()]);
    // the address is tied on without the model's events: telling the host about a warehouse with an address needs its cache
    $this->warehouse = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Ship DC', 'code' => 'C' . Str::random(6), 'status' => 'active']);
    DB::table('pallet_warehouses')->where('uuid', $this->warehouse->uuid)->update(['place_uuid' => $place]);
    $this->warehouse->refresh();
    // an order picked and packed into one carton that has a weight
    $this->packed = function (array $shipTo = [], int $units = 5) {
        $product = Product::create(['company_uuid' => $this->company, 'name' => 'Part ' . Str::random(4), 'sku' => 'CA-' . Str::random(8), 'weight' => 2, 'weight_unit' => 'kg', 'unit_cost' => 300]);
        $bin     = BinLocation::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_number' => 'B-' . Str::random(4), 'barcode' => 'BIN-' . Str::random(6)]);
        $row     = Inventory::create(['company_uuid' => $this->company, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'bin_location_uuid' => $bin->uuid, 'quantity' => 8, 'reserved_quantity' => 0, 'available_quantity' => 8, 'status' => 'active', 'unit_cost' => 300]);
        $order   = SalesOrder::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->warehouse->uuid, 'currency' => 'SGD', 'status' => 'confirmed', 'allow_partial' => true, 'order_number' => 'SO-' . Str::upper(Str::random(8)),
            'ship_to'                                 => $shipTo + ['name' => 'Ada Tan', 'line' => '10 Bayfront Avenue', 'city' => 'Singapore', 'postcode' => '018956', 'country' => 'SG', 'lat' => 1.2834, 'lng' => 103.8607, 'phone' => '+6560000000']]);
        SalesOrderItem::create(['company_uuid' => $this->company, 'sales_order_uuid' => $order->uuid, 'product_uuid' => $product->uuid, 'warehouse_uuid' => $this->warehouse->uuid, 'quantity' => $units, 'quantity_fulfilled' => 0, 'unit_price' => 1000, 'status' => 'pending']);
        $list = PickList::where('uuid', Picking::make([$order->uuid])['lists'][0]['uuid'])->first();
        Picking::start($list);
        foreach ($list->fresh()->items as $item) {
            $item->update(['located_at' => now(), 'scanned_at' => now()]);
            Picking::pick($list->fresh(), $item->uuid, (int) $item->quantity_requested);
        }
        Picking::complete($list->fresh());
        Packing::start($order->fresh());
        $show = Packing::show($order->fresh());
        foreach ($show['lines'] as $line) {
            Packing::set($order, $show['cartons'][0]['uuid'], $line['key'], $line['picked']);
        }
        $carton = Packing::show($order->fresh())['cartons'][0];
        Packing::edit($order, $carton['uuid'], ['weight' => $carton['expected'], 'status' => 'closed']);
        Packing::finish($order);

        return [$order->fresh(), $row, $product];
    };
    $this->connect = fn (string $carrier = 'test-parcel', array $more = []) => CarrierAccounts::save($more + ['carrier' => $carrier, 'values' => ['account_number' => '123456789', 'api_secret' => 'right']]);
    $this->rates   = fn (SalesOrder $order, array $data = []) => CarrierShipping::rates($order, Shipping::ready($order), $data);
    $this->calls   = fn (string $method) => array_values(array_filter(FakeParcelCarrier::$calls, fn ($call) => $call[0] === $method));
    $this->signed  = fn (CarrierAccount $account, array $body, string $secret = 'right') => new WebhookRequest('POST', ['x-test-signature' => hash_hmac('sha256', json_encode($body), $secret)], json_encode($body));
    $this->person  = function (string ...$may) {
        allow('pick sales-order');
        DB::table('users')->insert(['uuid' => $this->user, 'name' => 'Packer', 'type' => 'user']);
        DB::table('company_users')->insert(['uuid' => (string) Str::uuid(), 'company_uuid' => $this->company, 'user_uuid' => $this->user, 'status' => 'active']);
        session(['user' => $this->user]);
        foreach ($may as $one) {
            allow($one, $this->user);
        }
    };
});

afterEach(function () {
    Carriers::forget();
    FakeParcelCarrier::reset();
});

test('carriers: without a carrier extension nothing is offered and a typed carrier ships as before', function () {
    [$order] = ($this->packed)();
    $sheet   = Shipping::sheet($order);
    expect(Carriers::any())->toBeFalse()->and(CarrierAccounts::page())->carriers->toBe([])->accounts->toBe([])
        ->and($sheet['carriers'])->toBe(['installed' => 0, 'is_abroad' => false, 'accounts' => []])
        ->and(($this->rates)($order))->toBe(['rates' => [], 'failures' => [], 'asked' => 0])
        ->and(fn () => CarrierAccounts::save(['carrier' => 'test-parcel', 'values' => []]))->toThrow(RuntimeException::class, 'installed');

    $shipment = Shipping::ship($order, ['method' => 'carrier', 'carrier' => 'Any Post', 'service' => 'Road', 'price' => 1250, 'tracking_number' => 'AP-1']);
    $shown    = Shipping::show($shipment);
    expect($shipment->status)->toBe('shipped')->and($shipment->carrier)->toBe('Any Post')->and($shipment->tracking_number)->toBe('AP-1')->and((float) $shipment->price)->toBe(1250.0)->and($shipment->carrier_key)->toBeNull()
        ->and($shown['booking'])->toBeNull()->and(CarrierEvent::count())->toBe(0)->and(CarrierTracking::due())->toHaveCount(0)
        ->and(CarrierTracking::sweep())->toBe(['asked' => 0, 'changed' => 0, 'failed' => 0]);
    $this->artisan('pallet:track-shipments')->assertExitCode(0);
});

test('carriers: an extension registers a driver once, by object or by class, and Pallet reads its profile', function () {
    Carriers::register(FakeParcelCarrier::class);
    Carriers::register(new FakeCourier());
    Carriers::register(FakeParcelCarrier::class);
    $profile = Carriers::get('test-parcel')->profile();
    expect(array_keys(Carriers::all()))->toBe(['test-courier', 'test-parcel'])->and(Carriers::has('test-courier'))->toBeTrue()->and(Carriers::get('nobody'))->toBeNull()
        ->and($profile->can('returns'))->toBeTrue()->and($profile->isCourier())->toBeFalse()->and(Carriers::get('test-courier')->profile()->isCourier())->toBeTrue()
        ->and(Carriers::get('test-courier')->profile()->serves('sg'))->toBeTrue()->and(Carriers::get('test-courier')->profile()->serves('DE'))->toBeFalse()->and($profile->serves('DE'))->toBeTrue();
    $page = CarrierAccounts::page();
    expect(array_column($page['carriers'], 'key'))->toBe(['test-courier', 'test-parcel'])->and($page['carriers'][1])->kind->toBe('parcel')->has_sandbox->toBeTrue()->accounts->toBe(0)
        ->and(array_column($page['carriers'][1]['fields'], 'type'))->toBe(['text', 'secret', 'select', 'toggle'])
        ->and(fn () => Carriers::register(Shipping::class))->toThrow(InvalidArgumentException::class);
});

test('carriers: an account keeps its keys encrypted, never gives a secret back, is tested, and one is the default', function () {
    Carriers::register(FakeParcelCarrier::class);
    $account = ($this->connect)('test-parcel', ['name' => 'Main', 'is_default' => true, 'is_sandbox' => true, 'options' => ['default_service' => 'economy', 'label_format' => 'zpl', 'label_size' => 'nope'], 'warehouses' => [$this->warehouse->uuid, 'not-one']]);
    $raw     = DB::table('carrier_accounts')->where('uuid', $account->uuid)->value('credentials');
    $shape   = CarrierAccounts::shape($account);
    expect($raw)->not->toContain('right')->not->toContain('123456789')->and($account->secrets())->toMatchArray(['account_number' => '123456789', 'api_secret' => 'right', 'region' => 'eu'])
        ->and($account->toArray())->not->toHaveKey('credentials')
        ->and(json_encode($shape))->not->toContain('right')
        ->and((array) $shape['values'])->toBe(['account_number' => '123456789', 'region' => 'eu', 'saturday' => false])->and((array) $shape['secrets'])->toBe(['api_secret' => true])
        ->and($shape)->status->toBe('connected')->status_message->toBe('Account 123456789 · test mode')->is_default->toBeTrue()->warehouses->toBe([$this->warehouse->uuid])
        ->and((array) $shape['options'])->toBe(['default_service' => 'economy', 'label_format' => 'zpl'])
        ->and($shape['webhook_url'])->toEndWith("/carriers/test-parcel/webhook/{$account->public_id}")
        ->and(($this->calls)('connected'))->toHaveCount(1);

    // an empty secret keeps the one there is; a wrong one fails the test and says what the carrier said
    $same = CarrierAccounts::save(['values' => ['account_number' => '987', 'api_secret' => '']], $account->public_id);
    expect($same->secrets())->toMatchArray(['account_number' => '987', 'api_secret' => 'right'])->and($same->status)->toBe('connected');
    $wrong = CarrierAccounts::save(['values' => ['api_secret' => 'wrong']], $account->public_id);
    expect($wrong->status)->toBe('failed')->and($wrong->status_message)->toBe('The API secret is not right.');
    CarrierAccounts::save(['values' => ['api_secret' => 'right']], $account->public_id);
    expect(CarrierAccounts::test(CarrierAccounts::find($account->public_id)))->toBeTrue();

    // a second account of the same carrier; there is one default, and names are not shared
    $second = ($this->connect)('test-parcel', ['is_default' => true]);
    expect($second->name)->toBe('Test Parcel 2')->and(CarrierAccounts::isDefault($second))->toBeTrue()->and(CarrierAccounts::isDefault($account->fresh()))->toBeFalse()
        ->and(fn () => ($this->connect)('test-parcel', ['name' => 'main']))->toThrow(RuntimeException::class, 'already')
        ->and(fn () => CarrierAccounts::save(['carrier' => 'test-parcel', 'values' => ['account_number' => '1']]))->toThrow(RuntimeException::class, 'API secret is needed')
        ->and(fn () => ($this->connect)('test-parcel', ['values' => ['account_number' => '1', 'api_secret' => 'right', 'region' => 'mars']]))->toThrow(RuntimeException::class, 'Region');

    // turned off or removed, it is not asked; removing drops the keys and tells the driver
    CarrierAccounts::save(['is_enabled' => false], $second->public_id);
    expect(CarrierAccounts::usable($this->warehouse->uuid)->pluck('uuid')->all())->toBe([$account->uuid])->and(CarrierAccounts::usable((string) Str::uuid()))->toHaveCount(0);
    CarrierAccounts::remove($account->public_id);
    expect(CarrierAccounts::all()->pluck('uuid')->all())->toBe([$second->uuid])->and(DB::table('carrier_accounts')->where('uuid', $account->uuid)->value('credentials'))->toBeNull()->and(($this->calls)('disconnected'))->not->toBeEmpty();
});

test('carriers: an account can use credentials another product keeps, without a copy of them', function () {
    Carriers::register(FakeParcelCarrier::class);
    FakeParcelCarrier::$shared[$this->company] = [['id' => 'elsewhere:1', 'label' => 'From the other product', 'credentials' => ['account_number' => 'SHARED', 'api_secret' => 'right'], 'sandbox' => true]];
    expect(CarrierAccounts::page()['carriers'][0]['shared'])->toBe([['id' => 'elsewhere:1', 'label' => 'From the other product', 'is_sandbox' => true]]);
    $account = CarrierAccounts::save(['carrier' => 'test-parcel', 'credentials_source' => 'elsewhere:1', 'values' => []]);
    $context = CarrierAccounts::context($account);
    expect($account->status)->toBe('connected')->and($account->secrets()['api_secret'] ?? '')->toBe('')->and($context->credential('account_number'))->toBe('SHARED')->and($context->isSandbox)->toBeTrue()
        ->and(fn () => CarrierAccounts::save(['carrier' => 'test-parcel', 'credentials_source' => 'elsewhere:2', 'values' => []]))->toThrow(RuntimeException::class, 'not there any more');
    FakeParcelCarrier::$shared = [];
    expect(CarrierAccounts::test($account))->toBeFalse()->and($account->fresh()->status_message)->toContain('kept elsewhere');
});

test('carriers: rates come from every connected account, and one that fails does not stop the others', function () {
    Carriers::register(FakeParcelCarrier::class);
    Carriers::register(FakeCourier::class);
    $parcel                                                 = ($this->connect)('test-parcel', ['name' => 'Parcel main']);
    $broken                                                 = ($this->connect)('test-parcel', ['name' => 'Parcel second']);
    $courier                                                = ($this->connect)('test-courier');
    [$order]                                                = ($this->packed)();
    FakeParcelCarrier::$fails["rates:{$broken->public_id}"] = CarrierException::refused('No service to this postcode.');
    $sheet                                                  = Shipping::sheet($order);
    $found                                                  = ($this->rates)($order);
    expect($sheet['carriers']['installed'])->toBe(2)->and(array_column($sheet['carriers']['accounts'], 'name'))->toBe(['Parcel main', 'Parcel second', 'Test Courier'])
        ->and($found['asked'])->toBe(3)->and(array_column($found['rates'], 'service'))->toBe(['bike', 'economy', 'express'])->and(array_column($found['rates'], 'price'))->toBe([1200, 1250, 2600])
        ->and(array_column($found['rates'], 'currency'))->toBe(['SGD', 'EUR', 'EUR'])->and($found['rates'][1]['account'])->toBe(['id' => $parcel->public_id, 'name' => 'Parcel main'])->and($found['rates'][0]['kind'])->toBe('courier')
        ->and($found['rates'][1]['transit_days'])->toBe(4)->and($found['rates'][1]['arrives_at'])->not->toBeNull()->and($found['rates'][1]['id'])->toStartWith('rate_')
        ->and($found['failures'])->toHaveCount(1)->and($found['failures'][0])->message->toBe('No service to this postcode.')->kind->toBe('refused')->and($found['failures'][0]['account']['name'])->toBe('Parcel second')
        ->and(json_encode($found))->not->toContain('right')->not->toContain('quoted_for');

    // one account on its own, as the screen asks; a carrier that breaks altogether says only that it could not be reached
    FakeParcelCarrier::$fails["rates:{$broken->public_id}"] = new LogicException('a bug in the driver, with a secret in it');
    expect(($this->rates)($order, ['account' => $courier->public_id]))->asked->toBe(1)->rates->toHaveCount(1)
        ->and(($this->rates)($order, ['account' => $broken->public_id])['failures'][0]['message'])->toBe('Test Parcel could not be reached.')
        ->and(fn () => ($this->rates)($order, ['account' => 'carrier_account_nobody']))->toThrow(RuntimeException::class, 'not connected');

    // wrong keys found while asking mark the account
    FakeParcelCarrier::$fails["rates:{$parcel->public_id}"] = CarrierException::credentials('Your key was revoked.');
    ($this->rates)($order, ['account' => $parcel->public_id]);
    expect($parcel->fresh())->status->toBe('failed')->status_message->toBe('Your key was revoked.');
});

test('carriers: rates are refused in plain words when a carrier lacks what it needs', function () {
    Carriers::register(FakeParcelCarrier::class);
    Carriers::register(FakeCourier::class);
    ($this->connect)('test-parcel');
    ($this->connect)('test-courier');
    [$order] = ($this->packed)(['postcode' => null, 'lat' => null, 'lng' => null, 'phone' => null]);
    Package::where('sales_order_uuid', $order->uuid)->update(['weight' => null]);
    $carton = Package::where('sales_order_uuid', $order->uuid)->first();
    $found  = ($this->rates)($order->fresh());
    $said   = collect($found['failures'])->pluck('message', 'account.carrier_key');
    expect($found['rates'])->toBe([])->and(collect($found['failures'])->pluck('kind')->unique()->all())->toBe(['missing'])
        ->and($said['test-parcel'])->toContain("CTN-{$carton->number} has no weight")->toContain('The ship-to address has no postcode')
        ->and($said['test-courier'])->toContain('is not on the map')->toContain('has no phone number')
        ->and(($this->calls)('rates'))->toBe([]);

    // an address without a street is refused before anything else
    $order->update(['ship_to' => ['name' => 'Ada Tan', 'country' => 'SG']]);
    expect(($this->rates)($order->fresh())['failures'][0]['message'])->toBe('The ship-to address has no street. Add it on the order.');
    // a courier that does not work in the warehouse's country says so
    DB::table('places')->where('uuid', $this->warehouse->place_uuid)->update(['country' => 'DE']);
    $order->update(['ship_to' => ['name' => 'Ada', 'line' => '1 Weg', 'city' => 'Berlin', 'postcode' => '10115', 'country' => 'DE', 'lat' => 52.5, 'lng' => 13.4, 'phone' => '+49']]);
    $said = collect(($this->rates)($order->fresh())['failures'])->pluck('message', 'account.carrier_key');
    expect($said['test-courier'] ?? null)->toBe('Test Courier does not collect in DE.');
});

test('carriers: booking a rate makes the shipment with its cost, tracking and a label a carton, once', function () {
    Carriers::register(FakeParcelCarrier::class);
    $account       = ($this->connect)('test-parcel', ['options' => ['label_format' => 'zpl']]);
    [$order, $row] = ($this->packed)();
    $told          = [];
    Extensions::add(Extensions::SHIPMENT_EVENTS, 'test', function (Shipment $shipment, string $event) use (&$told) { $told[] = [$event, $shipment->price === null ? null : (int) $shipment->price, $shipment->tracking_number]; });
    $rate     = collect(($this->rates)($order)['rates'])->firstWhere('service', 'express');
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id'], 'price' => 1, 'carrier' => 'Typed over', 'tracking_number' => 'TYPED']);
    $shown    = Shipping::show($shipment);
    $carton   = Package::where('shipment_uuid', $shipment->uuid)->first();
    expect($shipment->status)->toBe('shipped')->and($shipment->carrier)->toBe('Test Parcel')->and($shipment->service)->toBe('Express')->and((int) $shipment->price)->toBe(2600)->and($shipment->currency)->toBe('EUR')
        ->and($shipment->carrier_key)->toBe('test-parcel')->and($shipment->carrier_account_uuid)->toBe($account->uuid)->and($shipment->carrier_kind)->toBe('parcel')->and($shipment->carrier_state)->toBe('booked')->and($shipment->carrier_status)->toBe('pending')
        ->and($shipment->carrier_reference)->toStartWith('BK-')->and($shipment->tracking_number)->toStartWith('TRK')->and($shipment->tracking_url)->toBe("https://track.test/{$shipment->tracking_number}")
        ->and($shipment->posted_at)->not->toBeNull()->and((int) $row->fresh()->quantity)->toBe(3)
        ->and($shown['booking'])->name->toBe('Test Parcel')->account->toBe('Test Parcel')->state->toBe('booked')->can_void->toBeTrue()->can_track->toBeTrue()->is_installed->toBeTrue()
        ->and($shown['booking']['documents'])->toHaveCount(1)->and($shown['booking']['documents'][0])->format->toBe('zpl')->parcel->toBe("CTN-{$carton->number}")
        ->and($shown['booking']['tracking_numbers'])->toBe([$shipment->tracking_number, data_get($carton->meta, 'tracking_number')])->and($shown['booking']['events'][0]['text'])->toBe('Label made by Test Parcel')
        ->and(json_encode($shown))->not->toContain('carrier-internal-1')
        ->and(array_column($told, 0))->toBe(['booked', 'shipped'])->and($told[0][1])->toBe(2600)->and($told[0][2])->toBe($shipment->tracking_number);

    // the driver was asked once, with the shipment's own id as the key, the carton's weight and the account's label format
    $asked = ($this->calls)('book');
    expect($asked)->toHaveCount(1)->and($asked[0][2]->reference)->toBe($shipment->uuid)->and($asked[0][2]->labelFormat)->toBe('zpl')->and($asked[0][2]->parcels[0]->weight)->toBeGreaterThan(0)->and($asked[0][2]->parcels[0]->items[0]->quantity)->toBe(5)
        ->and($asked[0][2]->to->postcode)->toBe('018956')->and($asked[0][2]->from->line1)->toBe('1 Dock Road')->and($asked[0][3]->id)->toBe('q-express')->and($asked[0][3]->meta)->toBe(['quoted_for' => "quote-{$order->uuid}"]);

    // booking again changes nothing and asks nobody
    $again = CarrierShipping::book($shipment->fresh());
    expect($again->carrier_reference)->toBe($shipment->carrier_reference)->and(($this->calls)('book'))->toHaveCount(1)->and(CarrierDocument::where('shipment_uuid', $shipment->uuid)->count())->toBe(1)
        ->and(fn () => CarrierShipping::bookAgain($shipment->fresh()))->toThrow(RuntimeException::class, 'booked with Test Parcel already');

    // the label's file, and to a printer only when it is ZPL
    $paper = CarrierShipping::document($shown['booking']['documents'][0]['id'], $shipment);
    expect(CarrierShipping::file($paper, $shipment->number))->content->toBe("label of CTN-{$carton->number}")->type->toBe('text/plain')->name->toBe("{$shipment->number}-CTN-{$carton->number}-label.zpl")
        ->and($carton->fresh()->label_printed_at)->not->toBeNull()->and(data_get($carton->fresh()->meta, 'tracking_number'))->toStartWith('TRK-CTN-');
    // while it is booked it cannot be undone or cancelled around the carrier
    expect(Shipping::undoRefusal($shipment->fresh()))->toContain('Void that booking first');
});

test('carriers: a rate is booked as it was quoted, for the cartons it was quoted for, and not twice', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order] = ($this->packed)();
    [$other] = ($this->packed)();
    $rate    = ($this->rates)($order)['rates'][0];
    expect(fn () => Shipping::ship($other, ['method' => 'carrier', 'rate' => $rate['id']]))->toThrow(RuntimeException::class, 'out of date')
        ->and(fn () => Shipping::ship($order, ['method' => 'carrier', 'rate' => 'rate_invented']))->toThrow(RuntimeException::class, 'out of date')
        ->and(Shipment::count())->toBe(0);
    session(['company' => (string) Str::uuid()]);
    expect(Cache::get('pallet:carrier-rate:' . session('company') . ':' . $rate['id']))->toBeNull();
    session(['company' => $this->company]);
    Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']]);
    expect(Shipment::count())->toBe(1)->and(Shipment::first()->service)->toBe('Economy')->and((int) Shipment::first()->price)->toBe(1250);
});

test('carriers: when the carrier refuses the booking nothing ships, and the cartons wait for another try', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order, $row]                    = ($this->packed)();
    $rate                             = ($this->rates)($order)['rates'][0];
    FakeParcelCarrier::$fails['book'] = CarrierException::refused('The receiver’s postcode is not served.');
    expect(fn () => Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']]))->toThrow(RuntimeException::class, 'Test Parcel: The receiver’s postcode is not served.');
    $failed = Shipment::first();
    expect($failed->status)->toBe('cancelled')->and($failed->carrier_state)->toBe('failed')->and($failed->posted_at)->toBeNull()->and((int) $row->fresh()->quantity)->toBe(8)
        ->and(Package::where('sales_order_uuid', $order->uuid)->whereNull('shipment_uuid')->count())->toBe(1)->and(Shipping::refusal($order->fresh()))->toBeNull();

    FakeParcelCarrier::$fails = [];
    $shipment                 = Shipping::ship($order->fresh(), ['method' => 'carrier', 'rate' => $rate['id']]);
    expect($shipment->status)->toBe('shipped')->and($shipment->carrier_state)->toBe('booked')->and((int) $row->fresh()->quantity)->toBe(3);
});

test('carriers: a carrier that does not answer may have taken it: the shipment waits and is booked again under the same reference, never twice', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order, $row] = ($this->packed)();
    $rate          = ($this->rates)($order)['rates'][0];
    // a driver that breaks is not a refusal by the carrier: its own text does not reach the screen, and nobody knows what the carrier did
    FakeParcelCarrier::$fails['book'] = new ErrorException('cURL error 28 with a key in it');
    expect(fn () => Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']]))->toThrow(Fleetbase\Pallet\Support\CarrierUnanswered::class, 'did not answer, so it is not known whether it took');
    $waiting = Shipment::first();
    expect($waiting->status)->toBe('waiting')->and($waiting->carrier_state)->toBe('booking')->and($waiting->posted_at)->toBeNull()->and((int) $row->fresh()->quantity)->toBe(8)
        ->and(Package::where('shipment_uuid', $waiting->uuid)->count())->toBe(1)->and(Shipping::show($waiting)['booking'])->is_unanswered->toBeTrue()->state->toBe('booking')
        ->and(Shipping::show($waiting)['book_refusal'])->toBeNull()
        ->and(DB::table('pallet_audits')->where('auditable_uuid', $order->uuid)->where('action', 'Carrier did not answer')->count())->toBe(1);
    // the carrier's own "try later" is the same: it may have it
    FakeParcelCarrier::$fails['book'] = CarrierException::unavailable();
    expect(fn () => CarrierShipping::bookAgain($waiting->fresh()))->toThrow(Fleetbase\Pallet\Support\CarrierUnanswered::class)
        ->and((int) data_get($waiting->fresh()->carrier_data, 'unanswered'))->toBe(2)->and(Shipment::count())->toBe(1);
    // each try went to the carrier with the same reference, after asking whether it has it already
    expect(array_map(fn ($call) => $call[2]->reference, ($this->calls)('book')))->toBe([$waiting->uuid, $waiting->uuid])->and(array_column(($this->calls)('find'), 2))->toBe([$waiting->uuid]);

    // it had taken it the first time: asked by the reference it says so, and it is not booked again
    FakeParcelCarrier::$fails                    = [];
    FakeParcelCarrier::$finds                    = true;
    FakeParcelCarrier::$bookings[$waiting->uuid] = new Fleetbase\Carriers\Booking('BK-FIRST', 'TRKFIRST', null, [new Fleetbase\Carriers\Label('pdf', 'the first label', null, 'CTN-1', 'TRK-CTN-1')], 2600, 'EUR', 'express');
    $booked                                      = CarrierShipping::bookAgain($waiting->fresh());
    expect(($this->calls)('book'))->toHaveCount(2)->and($booked->carrier_reference)->toBe('BK-FIRST')->and($booked->carrier_state)->toBe('booked')->and($booked->status)->toBe('shipped')->and((int) $row->fresh()->quantity)->toBe(3)
        ->and(data_get($booked->carrier_data, 'unanswered_at'))->toBeNull()->and(Shipping::show($booked)['booking']['is_unanswered'])->toBeFalse()->and(CarrierDocument::where('shipment_uuid', $booked->uuid)->count())->toBe(1);
});

test('carriers: a carrier that cannot be asked by reference is booked again with the same one, and another rate first asks the first carrier', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order]                          = ($this->packed)();
    $rates                            = ($this->rates)($order)['rates'];
    FakeParcelCarrier::$fails['book'] = CarrierException::unavailable();
    expect(fn () => Shipping::ship($order, ['method' => 'carrier', 'rate' => $rates[0]['id']]))->toThrow(Fleetbase\Pallet\Support\CarrierUnanswered::class);
    $waiting                  = Shipment::first();
    FakeParcelCarrier::$fails = [];
    // somebody chooses another rate: the first carrier had taken it, so that booking stands and no second one is made
    FakeParcelCarrier::$finds                    = true;
    FakeParcelCarrier::$bookings[$waiting->uuid] = new Fleetbase\Carriers\Booking('BK-FIRST', 'TRKFIRST');
    $other                                       = collect(CarrierShipping::rates($order->fresh(), Package::where('shipment_uuid', $waiting->uuid)->get())['rates'])->firstWhere('service', $rates[0]['service'] === 'express' ? 'economy' : 'express');
    $booked                                      = CarrierShipping::bookAgain($waiting->fresh(), ['rate' => $other['id']]);
    expect($booked->carrier_reference)->toBe('BK-FIRST')->and(($this->calls)('book'))->toHaveCount(1)->and($booked->service)->not->toBe($other['service_name']);
    // a shipment that waits unanswered can be cancelled here: the words say to look at the carrier first
    [$again]                          = ($this->packed)();
    FakeParcelCarrier::$finds         = false;
    FakeParcelCarrier::$fails['book'] = CarrierException::unavailable();
    expect(fn () => Shipping::ship($again, ['method' => 'carrier', 'rate' => ($this->rates)($again)['rates'][0]['id']]))->toThrow(Fleetbase\Pallet\Support\CarrierUnanswered::class, 'own account before shipping another way');
    FakeParcelCarrier::$fails = [];
    $second                   = Shipment::orderByDesc('id')->first();
    $done                     = CarrierShipping::bookAgain($second);
    expect($done->carrier_state)->toBe('booked')->and(array_column(($this->calls)('find'), 2))->toContain($second->uuid)->and(collect(($this->calls)('book'))->filter(fn ($call) => $call[2]->reference === $second->uuid))->toHaveCount(2);
});

test('carriers: times keep their moment whatever zone the carrier gave them in', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order]  = ($this->packed)();
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => ($this->rates)($order)['rates'][0]['id']]);
    CarrierEvent::where('shipment_uuid', $shipment->uuid)->update(['occurred_at' => now()->subDay()]);
    $at                          = Illuminate\Support\Carbon::parse(now()->subHours(2)->setTimezone('+08:00')->format('Y-m-d\TH:i:sP'));
    FakeParcelCarrier::$tracking = new Tracking(TrackingStatus::IN_TRANSIT, [new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Picked up', $at)], Illuminate\Support\Carbon::parse(now()->addDay()->setTimezone('-05:00')->format('Y-m-d\TH:i:sP')));
    $shipment                    = CarrierTracking::poll($shipment->fresh())->fresh();
    $event                       = CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('source', 'poll')->first();
    expect($at->getOffset())->toBe(8 * 3600)->and(abs($event->occurred_at->getTimestamp() - $at->getTimestamp()))->toBeLessThan(2)->and(abs($shipment->carrier_status_at->getTimestamp() - $at->getTimestamp()))->toBeLessThan(2)
        ->and(abs($shipment->expected_at->getTimestamp() - now()->addDay()->getTimestamp()))->toBeLessThan(5);
});

test('carriers: updates that arrive out of order change nothing, and a booking the carrier cancelled to replace it comes back under the new reference', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order]  = ($this->packed)();
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => ($this->rates)($order)['rates'][0]['id']]);
    $old      = $shipment->carrier_reference;
    $push     = fn (Tracking $update) => CarrierTracking::push('test-parcel', $this->company, $update);
    $push(new Tracking(TrackingStatus::OUT_FOR_DELIVERY, [new TrackingEvent(TrackingStatus::OUT_FOR_DELIVERY, 'With the courier', now()->subMinutes(10))], reference: $old, driver: ['name' => 'Lee', 'photo' => 'https://img.test/lee.jpg']));
    // what happened earlier arrives later: it is kept as an event and the status stays
    $late = $push(new Tracking(TrackingStatus::IN_TRANSIT, [new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Left the depot', now()->subMinutes(40))], reference: $old, driver: ['name' => 'Somebody earlier']));
    expect($late->carrier_status)->toBe('out_for_delivery')->and(CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('description', 'Left the depot')->count())->toBe(1)
        ->and(data_get($late->carrier_data, 'driver'))->toBe(['photo_url' => 'https://img.test/lee.jpg', 'name' => 'Lee']);

    // the carrier calls it off itself, then says it replaced it
    $gone = $push(new Tracking(TrackingStatus::CANCELLED, [new TrackingEvent(TrackingStatus::CANCELLED, 'Cancelled by the carrier', now()->subMinutes(5))], reference: $old));
    expect($gone->carrier_state)->toBe('voided')->and(data_get($gone->carrier_data, 'voided_by'))->toBe('carrier')->and(data_get($gone->meta, 'is_bought'))->toBeFalse();
    // without a new reference a cancelled booking stays cancelled
    expect($push(new Tracking(TrackingStatus::IN_TRANSIT, [new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Scanned', now())], reference: $old)))->toBeNull();
    $back = $push(new Tracking(TrackingStatus::PENDING, [new TrackingEvent(TrackingStatus::PENDING, 'Order replaced', now()->subMinutes(4))], reference: $old, newReference: 'BK-NEW'));
    expect($back->carrier_state)->toBe('booked')->and($back->carrier_reference)->toBe('BK-NEW')->and($back->carrier_status)->toBe('pending')->and(data_get($back->meta, 'is_bought'))->toBeTrue()->and(data_get($back->carrier_data, 'voided_by'))->toBeNull()
        ->and(Shipping::show($back)['booking']['events'][0]['text'])->toContain('replaced the booking');
    // from now on it is followed under the new reference
    expect($push(new Tracking(TrackingStatus::IN_TRANSIT, [new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Picked up again', now())], reference: 'BK-NEW'))->carrier_status)->toBe('in_transit');

    // a booking somebody voided here is not brought back by the carrier
    [$other]  = ($this->packed)();
    $second   = Shipping::ship($other, ['method' => 'carrier', 'rate' => ($this->rates)($other)['rates'][0]['id']]);
    $ref      = $second->carrier_reference;
    Shipment::where('uuid', $second->uuid)->update(['posted_at' => now()->subDays(40), 'created_at' => now()->subDays(40)]);
    CarrierShipping::void(Shipment::where('uuid', $second->uuid)->first());
    expect($push(new Tracking(TrackingStatus::PENDING, [], reference: $ref, newReference: 'BK-OTHER')))->toBeNull()->and(Shipment::where('uuid', $second->uuid)->value('carrier_state'))->toBe('voided');
});

test('carriers: a pickup gets the parcels of its booking and can be taken back, alone or with the booking', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order]  = ($this->packed)();
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => ($this->rates)($order)['rates'][0]['id']]);
    $window   = ['from' => now()->addHour()->toIso8601String(), 'until' => now()->addHours(4)->toIso8601String()];
    $with     = CarrierShipping::pickup($shipment, $window);
    $asked    = ($this->calls)('schedulePickup')[0][3];
    expect($asked)->toBeInstanceOf(Fleetbase\Carriers\ShipmentRequest::class)->and($asked->parcels)->toHaveCount(1)->and($asked->parcels[0]->weight)->toBeGreaterThan(0)->and($asked->reference)->toBe($shipment->uuid)
        ->and(Shipping::show($with->fresh())['booking'])->can_cancel_pickup->toBeTrue()->can_pickup->toBeFalse();
    $without = CarrierShipping::cancelPickup($with->fresh());
    expect(($this->calls)('cancelPickup')[0])->toBe(['cancelPickup', CarrierAccount::first()->public_id, 'PU-1', $shipment->carrier_reference])->and(data_get($without->fresh()->carrier_data, 'pickup'))->toBeNull()
        ->and(Shipping::show($without->fresh())['booking'])->can_cancel_pickup->toBeFalse()->can_pickup->toBeTrue()->and(fn () => CarrierShipping::cancelPickup($without->fresh()))->toThrow(RuntimeException::class, 'has no collection booked');
    // voiding the booking takes its collection back too
    CarrierShipping::pickup($without->fresh(), $window);
    $did = CarrierShipping::void($without->fresh());
    expect(($this->calls)('cancelPickup'))->toHaveCount(2)->and($did)->not->toHaveKey('pickup_left')->and(data_get($did['shipment']->fresh()->carrier_data, 'pickup'))->toBeNull();

    // a carrier that will not take it back: the void stands and says which collection is left
    [$other] = ($this->packed)();
    $second  = Shipping::ship($other, ['method' => 'carrier', 'rate' => ($this->rates)($other)['rates'][0]['id']]);
    CarrierShipping::pickup($second, $window);
    FakeParcelCarrier::$fails['cancelPickup'] = CarrierException::refused('The driver is on the way.');
    expect(fn () => CarrierShipping::cancelPickup($second->fresh()))->toThrow(RuntimeException::class, 'Test Parcel: The driver is on the way.');
    $left = CarrierShipping::void($second->fresh());
    expect($left['pickup_left'])->toBe('PU-1')->and($left['shipment']->fresh()->carrier_state)->toBe('voided')->and(Shipping::show($left['shipment']->fresh())['booking']['pickup_left'])->toBe('PU-1');
});

test('carriers: tracking numbers a parcel, papers that come later, customs choices and what a carrier needs of the sender', function () {
    Carriers::register($driver = new class extends FakeParcelCarrier {
        public static array $needs = [];

        public function profile(): Fleetbase\Carriers\CarrierProfile
        {
            $usual = parent::profile();

            return new Fleetbase\Carriers\CarrierProfile($usual->key, $usual->name, $usual->kind, $usual->capabilities, $usual->fields, $usual->services, [], [...$usual->requires, ...static::$needs], $usual->labelFormats, $usual->labelSizes, true);
        }

        public function book(Fleetbase\Carriers\Account $account, Fleetbase\Carriers\ShipmentRequest $request, Fleetbase\Carriers\Rate $rate): Fleetbase\Carriers\Booking
        {
            $this->called('book', $account, $request, $rate);

            // one file for every parcel: their numbers come beside it
            return new Fleetbase\Carriers\Booking('BK-ONE', 'WAYBILL1', null, [new Fleetbase\Carriers\Label('pdf', 'every label')], parcels: array_combine(array_map(fn ($parcel) => $parcel->reference, $request->parcels), array_map(fn ($parcel) => 'PIECE-' . $parcel->reference, $request->parcels)));
        }
    });
    $account = ($this->connect)('test-parcel', ['options' => ['label_size' => 'A4']]);
    expect($account->options)->toBe(['label_size' => 'A4'])->and($driver->profile()->toArray()['label_sizes'])->toBe([['code' => '4x6', 'name' => '4x6'], ['code' => 'A4', 'name' => 'A4 sheet']]);
    [$order, , $product] = ($this->packed)();
    $product->update(['meta' => ['hs_code' => '8481.80', 'country_of_origin' => 'DE', 'customs_description' => 'Brass ball valve']]);
    // inside one country nothing is said about duties
    ($this->rates)($order);
    $home = ($this->calls)('rates')[0][2];
    expect($home->incoterm)->toBeNull()->and($home->exportReason)->toBeNull()->and($home->labelSize)->toBe('A4')->and($home->parcels[0]->items[0])->hsCode->toBe('8481.80')->origin->toBe('DE')->description->toBe('Brass ball valve')
        ->and(CarrierShipping::forSheet($order)['is_abroad'])->toBeFalse();
    // across a border the receiver pays them unless somebody says otherwise, and what was said is booked with
    $order->update(['ship_to' => ['country' => 'MY', 'city' => 'Johor Bahru', 'postcode' => '80000'] + (array) $order->ship_to]);
    ($this->rates)($order->fresh());
    $rate             = ($this->rates)($order->fresh(), ['incoterm' => 'ddp', 'export_reason' => 'Sample'])['rates'][0];
    [, $usual, $said] = array_column(($this->calls)('rates'), 2);
    expect([$usual->incoterm, $usual->exportReason, $said->incoterm, $said->exportReason])->toBe(['DAP', 'sale', 'DDP', 'sample'])->and(CarrierShipping::forSheet($order->fresh())['is_abroad'])->toBeTrue();
    $shipment = Shipping::ship($order->fresh(), ['method' => 'carrier', 'rate' => $rate['id']]);
    $booked   = ($this->calls)('book')[0][2];
    $carton   = Package::where('shipment_uuid', $shipment->uuid)->first();
    expect($booked->incoterm)->toBe('DDP')->and($booked->exportReason)->toBe('sample')->and(Shipping::show($shipment))->is_abroad->toBeTrue()->and(Shipping::show($shipment)['booking'])->incoterm->toBe('DDP')->tracking_numbers->toBe(['WAYBILL1', "PIECE-CTN-{$carton->number}"])
        ->and(data_get($carton->meta, 'tracking_number'))->toBe("PIECE-CTN-{$carton->number}")->and($shipment->tracking_number)->toBe('WAYBILL1');
    // a tracking number of one piece finds the shipment
    $proof = new Fleetbase\Carriers\Label('pdf', 'signed by A. Tan', null, null, null, Fleetbase\Carriers\Label::PROOF);
    $found = CarrierTracking::push('test-parcel', $this->company, new Tracking(TrackingStatus::DELIVERED, [new TrackingEvent(TrackingStatus::DELIVERED, 'Delivered', now())], trackingNumber: "PIECE-CTN-{$carton->number}", documents: [$proof]));
    expect($found?->uuid)->toBe($shipment->uuid)->and(array_column(Shipping::show($found)['booking']['documents'], 'kind'))->toBe(['label', 'proof']);
    // the same paper with the next answer is not kept again
    FakeParcelCarrier::$tracking = new Tracking(TrackingStatus::DELIVERED, [], documents: [$proof, new Fleetbase\Carriers\Label('pdf', null, 'https://carrier.test/waybill.pdf', null, null, Fleetbase\Carriers\Label::WAYBILL)]);
    CarrierTracking::apply($found->fresh(), FakeParcelCarrier::$tracking, 'poll');
    CarrierTracking::apply($found->fresh(), FakeParcelCarrier::$tracking, 'poll');
    expect(CarrierDocument::where('shipment_uuid', $shipment->uuid)->pluck('kind')->all())->toBe(['label', 'proof', 'waybill']);

    // what a carrier needs of the sender is asked for in words
    $driver::$needs = [Fleetbase\Carriers\Requirement::FROM_CITY, Fleetbase\Carriers\Requirement::FROM_PHONE];
    [$next]         = ($this->packed)();
    DB::table('places')->where('company_uuid', $this->company)->update(['city' => null]);
    expect(($this->rates)(SalesOrder::where('uuid', $next->uuid)->first())['failures'][0]['message'])->toContain('Ship DC’s address has no city. Add it to the warehouse.')->toContain('has no phone number');
    DB::table('places')->where('company_uuid', $this->company)->update(['city' => 'Singapore', 'phone' => '+6561111111']);
    expect(($this->rates)(SalesOrder::where('uuid', $next->uuid)->first())['failures'])->toBe([]);
});

test('carriers: an account can be connected with a note, and an extension with its own listener gets the account by its id', function () {
    Carriers::register(FakeParcelCarrier::class);
    FakeParcelCarrier::$says = CarrierException::notice('Test Parcel could not reach this server, so shipments are followed by asking.');
    $account                 = ($this->connect)('test-parcel');
    expect($account->status)->toBe('connected')->and(CarrierAccounts::shape($account))->note->toBe('Test Parcel could not reach this server, so shipments are followed by asking.')->status->toBe('connected');
    // saved again without the trouble, the note goes
    FakeParcelCarrier::$says = null;
    expect(CarrierAccounts::shape(CarrierAccounts::save(['name' => 'Main'], $account->public_id))['note'])->toBeNull();
    // anything else it throws there still marks the account
    FakeParcelCarrier::$says = CarrierException::refused('The webhook address is not allowed.');
    expect(CarrierAccounts::save(['name' => 'Main 2'], $account->public_id))->status->toBe('failed')->status_message->toBe('The webhook address is not allowed.');
    FakeParcelCarrier::$says = null;
    CarrierAccounts::save(['name' => 'Main'], $account->public_id);

    $given = CarrierAccounts::account('test-parcel', $account->public_id);
    expect($given)->toBeInstanceOf(Fleetbase\Carriers\Account::class)->and($given->credential('api_secret'))->toBe('right')->and($given->companyUuid)->toBe($this->company)
        ->and(CarrierAccounts::account('test-parcel', 'nobody'))->toBeNull()->and(CarrierAccounts::account('test-courier', $account->public_id))->toBeNull();
    CarrierAccounts::save(['is_enabled' => false], $account->public_id);
    expect(CarrierAccounts::account('test-parcel', $account->public_id))->toBeNull();
});

test('carriers: voiding a booking tells the carrier and takes the shipment back, or says why it cannot', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order, $row]                      = ($this->packed)();
    $shipment                           = Shipping::ship($order, ['method' => 'carrier', 'rate' => ($this->rates)($order)['rates'][0]['id']]);
    FakeParcelCarrier::$fails['cancel'] = CarrierException::refused('It was collected already.');
    expect(fn () => CarrierShipping::void($shipment->fresh()))->toThrow(RuntimeException::class, 'Test Parcel: It was collected already.')->and($shipment->fresh()->carrier_state)->toBe('booked');
    FakeParcelCarrier::$fails = [];
    $did                      = CarrierShipping::void($shipment->fresh());
    expect($did['then'])->toBe('undone')->and(($this->calls)('cancel'))->toHaveCount(2)->and(($this->calls)('cancel')[1][2])->toBe($shipment->carrier_reference)
        ->and($did['shipment']->fresh())->status->toBe('cancelled')->carrier_state->toBe('voided')->carrier_status->toBe('cancelled')
        ->and((int) $row->fresh()->quantity)->toBe(8)->and(CarrierDocument::where('shipment_uuid', $shipment->uuid)->count())->toBe(0)
        ->and(Package::where('sales_order_uuid', $order->uuid)->whereNull('shipment_uuid')->count())->toBe(1)
        ->and(fn () => CarrierShipping::void($shipment->fresh()))->toThrow(RuntimeException::class, 'no booking');

    // the same cartons go out again with a new booking: the carrier gets another key
    $next = Shipping::ship($order->fresh(), ['method' => 'carrier', 'rate' => ($this->rates)($order->fresh())['rates'][0]['id']]);
    expect($next->uuid)->not->toBe($shipment->uuid)->and($next->carrier_reference)->not->toBe($shipment->carrier_reference);

    // an account that was removed, or an extension that is gone: it can only be said that it was cancelled with the carrier
    Carriers::forget();
    expect(fn () => CarrierShipping::void($next->fresh()))->toThrow(RuntimeException::class, 'not installed any more')->and(Shipping::show($next->fresh())['booking'])->is_installed->toBeFalse()->can_void->toBeFalse();
    expect(CarrierShipping::void($next->fresh(), true)['shipment']->fresh()->carrier_state)->toBe('voided');
});

test('carriers: tracking is asked on demand and by the job, events are kept once, and delivered completes the shipment', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order] = ($this->packed)();
    $told    = [];
    Extensions::add(Extensions::SHIPMENT_EVENTS, 'test', function (Shipment $shipment, string $event) use (&$told) { $told[] = $event; });
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => ($this->rates)($order)['rates'][0]['id']]);
    // it was booked yesterday
    CarrierEvent::where('shipment_uuid', $shipment->uuid)->update(['occurred_at' => now()->subDay()]);
    $picked                      = new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Picked up', now()->subHours(3), 'PU', 'Singapore');
    FakeParcelCarrier::$tracking = new Tracking(TrackingStatus::IN_TRANSIT, [$picked], now()->addDays(2));
    $shipment                    = CarrierTracking::poll($shipment->fresh());
    expect($shipment->carrier_status)->toBe('in_transit')->and($shipment->status)->toBe('shipped')->and($shipment->tracked_at)->not->toBeNull()->and($shipment->expected_at->isSameDay(now()->addDays(2)))->toBeTrue();
    // the same answer again adds nothing
    CarrierTracking::poll($shipment->fresh());
    expect(CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('source', 'poll')->count())->toBe(1);

    // the job asks only what is due (this carrier sends updates itself, so it is asked every six hours), and never lets a failing carrier stop it
    expect(CarrierTracking::due())->toHaveCount(0);
    Shipment::where('uuid', $shipment->uuid)->update(['tracked_at' => now()->subHours(7)]);
    FakeParcelCarrier::$tracking = new Tracking(TrackingStatus::EXCEPTION, [$picked, new TrackingEvent(TrackingStatus::EXCEPTION, 'Address not found', now()->subHour(), 'AD')]);
    session(['company' => null]);
    expect(CarrierTracking::due())->toHaveCount(1)->and(CarrierTracking::sweep())->toBe(['asked' => 1, 'changed' => 1, 'failed' => 0])->and(session('company'))->toBeNull();
    session(['company' => $this->company]);
    expect($shipment->fresh())->carrier_status->toBe('exception')->status->toBe('shipped');
    Shipment::where('uuid', $shipment->uuid)->update(['tracked_at' => now()->subHours(7)]);
    FakeParcelCarrier::$fails['track'] = CarrierException::unavailable('Try later.');
    expect(CarrierTracking::sweep())->toBe(['asked' => 1, 'changed' => 0, 'failed' => 1])->and(CarrierTracking::due())->toHaveCount(0);
    FakeParcelCarrier::$fails = [];

    FakeParcelCarrier::$tracking = new Tracking(TrackingStatus::DELIVERED, [new TrackingEvent(TrackingStatus::DELIVERED, 'Delivered to A. Tan', now()->subMinutes(5), 'OK')], proof: ['signed_by' => 'A. Tan']);
    $shipment                    = CarrierTracking::poll($shipment->fresh());
    $shown                       = Shipping::show($shipment);
    expect($shipment->status)->toBe('delivered')->and($shipment->delivered_at)->not->toBeNull()->and($shipment->carrier_status)->toBe('delivered')
        ->and($shown['booking'])->can_track->toBeFalse()->proof->toBe(['signed_by' => 'A. Tan'])->and(array_column($shown['booking']['events'], 'text'))->toBe(['Delivered to A. Tan', 'Address not found', 'Picked up', 'Label made by Test Parcel'])
        ->and(CarrierTracking::due())->toHaveCount(0)->and(CarrierShipping::voidRefusal($shipment))->toContain('was delivered')
        ->and($told)->toBe(['booked', 'shipped', 'tracking', 'tracking', 'delivered', 'tracking']);
    // a late scan after the end is kept and changes nothing
    $after = CarrierTracking::apply($shipment->fresh(), new Tracking(TrackingStatus::IN_TRANSIT, [new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Scanned at depot', now())]), 'poll');
    expect($after->carrier_status)->toBe('delivered')->and($after->status)->toBe('delivered');
    // the order's history has the carrier's steps
    expect(DB::table('pallet_audits')->where('auditable_uuid', $order->uuid)->whereIn('action', ['Carrier booked', 'Carrier update'])->count())->toBe(4);
});

test('carriers: a webhook is taken only with the carrier’s signature, and moves the shipment it names', function () {
    Carriers::register(FakeParcelCarrier::class);
    $account  = ($this->connect)('test-parcel');
    [$order]  = ($this->packed)();
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => ($this->rates)($order)['rates'][0]['id']]);
    $body     = ['events' => [['reference' => $shipment->carrier_reference, 'status' => 'out_for_delivery', 'text' => 'With the courier', 'at' => now()->subMinutes(10)->toIso8601String(), 'id' => 'evt-1']]];
    session(['company' => null]);

    expect(CarrierTracking::webhook('test-parcel', $account->public_id, ($this->signed)($account, $body, 'forged')))->toBe([401, ['error' => 'The signature does not match.']])
        ->and($shipment->fresh()->carrier_status)->toBe('pending')
        ->and(CarrierTracking::webhook('test-parcel', 'carrier_account_nobody', ($this->signed)($account, $body))[0])->toBe(404)
        ->and(CarrierTracking::webhook('nobody', $account->public_id, ($this->signed)($account, $body))[0])->toBe(404);
    expect(CarrierTracking::webhook('test-parcel', $account->public_id, ($this->signed)($account, $body)))->toBe([200, ['status' => 'ok', 'updated' => 1]])
        ->and($shipment->fresh()->carrier_status)->toBe('out_for_delivery')->and(session('company'))->toBeNull();
    // an extension that takes the carrier's calls at its own address hands the update over itself
    expect(CarrierTracking::push('test-parcel', (string) Str::uuid(), new Tracking(TrackingStatus::EXCEPTION, reference: $shipment->carrier_reference)))->toBeNull()
        ->and(CarrierTracking::push('test-parcel', $this->company, new Tracking(TrackingStatus::OUT_FOR_DELIVERY, reference: $shipment->carrier_reference))?->uuid)->toBe($shipment->uuid)
        ->and($shipment->fresh()->carrier_status)->toBe('out_for_delivery');
    // sent twice, kept once
    CarrierTracking::webhook('test-parcel', $account->public_id, ($this->signed)($account, $body));
    expect(CarrierEvent::where('shipment_uuid', $shipment->uuid)->where('source', 'webhook')->count())->toBe(1);

    // by tracking number, through the address itself; a carrier's challenge is answered as it asks
    $done     = ['events' => [['tracking_number' => $shipment->tracking_number, 'status' => 'delivered', 'text' => 'Delivered', 'at' => now()->toIso8601String(), 'id' => 'evt-2']]];
    $request  = Request::create("/carriers/test-parcel/webhook/{$account->public_id}", 'POST', [], [], [], ['HTTP_X_TEST_SIGNATURE' => hash_hmac('sha256', json_encode($done), 'right'), 'CONTENT_TYPE' => 'application/json'], json_encode($done));
    $response = app(Fleetbase\Http\Controllers\CarrierWebhookController::class)->handle($request, 'test-parcel', $account->public_id);
    expect($response->getStatusCode())->toBe(200)->and($shipment->fresh())->status->toBe('delivered')->carrier_status->toBe('delivered');
    expect(CarrierTracking::webhook('test-parcel', $account->public_id, ($this->signed)($account, ['challenge' => 'abc'])))->toBe([200, ['challenge' => 'abc']]);
    // Pallet not using an account any more does not stop what it booked from being followed; an account that is
    // turned off for everybody takes nothing
    session(['company' => $this->company]);
    CarrierAccounts::save(['is_enabled' => false], $account->public_id);
    expect(CarrierTracking::webhook('test-parcel', $account->public_id, ($this->signed)($account, $body))[0])->toBe(200)->and($account->fresh()->is_enabled)->toBeTrue();
    Fleetbase\Carriers\Accounts::save(['is_enabled' => false], $account->public_id);
    expect(CarrierTracking::webhook('test-parcel', $account->public_id, ($this->signed)($account, $body))[0])->toBe(404);
    expect(collect(app('router')->getRoutes()->getRoutes())->contains(fn ($route) => str_contains($route->uri(), 'carriers/{carrier}/webhook/{account}')))->toBeTrue();
});

test('carriers: a courier booking has a driver and no label, waits for the collection, and leaves stock when the driver has it', function () {
    Carriers::register(FakeCourier::class);
    $account       = ($this->connect)('test-courier');
    [$order, $row] = ($this->packed)();
    $rate          = ($this->rates)($order)['rates'][0];
    $shipment      = Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']]);
    $shown         = Shipping::show($shipment);
    expect($rate)->kind->toBe('courier')->has_labels->toBeFalse()->price->toBe(1200)
        ->and($shipment->status)->toBe('waiting')->and($shipment->post_at)->toBe('collection')->and($shipment->carrier_kind)->toBe('courier')->and($shipment->tracking_number)->toBeNull()->and($shipment->tracking_url)->toStartWith('https://track.test/live/')
        ->and((int) $row->fresh()->quantity)->toBe(8)->and($shown['booking'])->documents->toBe([])->driver->toBeNull()->status->toBe('pending')
        ->and(($this->calls)('book')[0][3]->meta)->toBe(['stops' => ['a', 'b']]);

    $driver = ['name' => 'Wei', 'phone' => '+6591111111', 'plate' => 'SGX1'];
    $update = ['events' => [['reference' => $shipment->carrier_reference, 'status' => 'pending', 'text' => 'Driver assigned', 'at' => now()->subMinutes(9)->toIso8601String()]]];
    CarrierTracking::apply($shipment->fresh(), new Tracking(TrackingStatus::PENDING, [new TrackingEvent(TrackingStatus::PENDING, 'Driver assigned', now()->subMinutes(9))], now()->addHour(), $driver), 'webhook');
    expect(Shipping::show($shipment->fresh())['booking']['driver'])->toBe($driver)->and($shipment->fresh()->status)->toBe('waiting');
    // the courier replaced the order by another one: later updates and questions use the new reference, and the cost follows
    CarrierTracking::apply($shipment->fresh(), new Tracking(TrackingStatus::PENDING, [], amount: 1350, currency: 'SGD', newReference: 'ORD-REPLACED'), 'webhook');
    expect($shipment->fresh())->carrier_reference->toBe('ORD-REPLACED')->carrier_state->toBe('booked')->and((int) $shipment->fresh()->price)->toBe(1350);
    FakeParcelCarrier::$tracking = new Tracking(TrackingStatus::IN_TRANSIT, [new TrackingEvent(TrackingStatus::IN_TRANSIT, 'Picked up', now()->subMinute())], null, $driver);
    $shipment                    = CarrierTracking::poll($shipment->fresh());
    expect($shipment->status)->toBe('shipped')->and($shipment->posted_at)->not->toBeNull()->and((int) $row->fresh()->quantity)->toBe(3)->and(data_get($shipment->carrier_data, 'driver.name'))->toBe('Wei');

    // the courier calls it off itself: the booking is gone, the shipment stays to be booked again or cancelled
    [$second] = ($this->packed)();
    $waiting  = Shipping::ship($second, ['method' => 'carrier', 'rate' => ($this->rates)($second)['rates'][0]['id']]);
    $gone     = CarrierTracking::apply($waiting->fresh(), new Tracking(TrackingStatus::CANCELLED, [new TrackingEvent(TrackingStatus::CANCELLED, 'No driver found', now())]), 'webhook');
    expect($gone->carrier_state)->toBe('voided')->and($gone->status)->toBe('waiting')->and(CarrierShipping::bookRefusal($gone))->toBeNull();
    $again = CarrierShipping::bookAgain($gone, ['rate' => collect(CarrierShipping::rates($second->fresh(), Package::where('shipment_uuid', $gone->uuid)->get())['rates'])->first()['id']]);
    expect($again->carrier_state)->toBe('booked')->and($again->carrier_status)->toBe('pending')->and($again->carrier_reference)->not->toBe($waiting->carrier_reference)->and(end(FakeParcelCarrier::$calls)[2]->reference)->toBe("{$gone->uuid}-1");
    // a shipment that has not left is cancelled when its booking is voided
    expect(CarrierShipping::void($again->fresh())['then'])->toBe('cancelled')->and($again->fresh()->status)->toBe('cancelled');

    // stock set to leave at once posts on booking
    PalletSettings::save(['fulfilment' => ['stock_leaves' => 'now']]);
    [$third] = ($this->packed)();
    expect(Shipping::ship($third, ['method' => 'carrier', 'rate' => ($this->rates)($third)['rates'][0]['id']])->status)->toBe('shipped');
});

test('carriers: a shipment whose carrier was typed can be booked afterwards, and a pickup can be asked for', function () {
    Carriers::register(FakeParcelCarrier::class);
    ($this->connect)('test-parcel');
    [$order]  = ($this->packed)();
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'carrier' => 'Any Post']);
    $rate     = collect(CarrierShipping::rates($order->fresh(), Package::where('shipment_uuid', $shipment->uuid)->get())['rates'])->firstWhere('service', 'express');
    $booked   = CarrierShipping::bookAgain($shipment->fresh(), ['rate' => $rate['id']]);
    expect($booked->carrier)->toBe('Test Parcel')->and($booked->carrier_state)->toBe('booked')->and($booked->status)->toBe('shipped')->and((int) $booked->price)->toBe(2600)->and(Shipping::show($booked)['booking']['can_pickup'])->toBeTrue()
        ->and(fn () => CarrierShipping::pickup($booked, ['from' => now()->addHour()->toIso8601String()]))->toThrow(RuntimeException::class, 'from when until when');
    $with = CarrierShipping::pickup($booked, ['from' => now()->addHour()->toIso8601String(), 'until' => now()->addHours(4)->toIso8601String()]);
    expect(Shipping::show($with->fresh())['booking'])->can_pickup->toBeFalse()->and(data_get($with->fresh()->carrier_data, 'pickup.reference'))->toBe('PU-1');
    // it left a while ago and cannot be undone any more: the booking is voided and the shipment stays
    Shipment::where('uuid', $booked->uuid)->update(['posted_at' => now()->subDays(40), 'created_at' => now()->subDays(40)]);
    $did = CarrierShipping::void(Shipment::where('uuid', $booked->uuid)->first());
    expect($did['then'])->toBeIn(['kept', 'undone'])->and($did['shipment']->fresh()->carrier_state)->toBe('voided');
});

test('carriers: a return gets a label from a connected carrier that makes them, and it can be voided', function () {
    Carriers::register(FakeParcelCarrier::class);
    Carriers::register(FakeCourier::class);
    $account = ($this->connect)('test-parcel');
    ($this->connect)('test-courier');
    [$order, , $product] = ($this->packed)();
    $product->update(['meta' => ['hs_code' => '8481.80', 'country_of_origin' => 'DE']]);
    Shipping::ship($order, ['method' => 'pickup']);
    $line   = SalesReturns::form($order->fresh())['lines'][0];
    $return = SalesReturns::create($order->fresh(), ['lines' => [['item_uuid' => $line['item_uuid'], 'lot' => $line['lot'], 'quantity' => 2, 'reason' => 'faulty']]]);
    $shown  = SalesReturns::show($return);
    expect($shown['carrier_label']['label'])->toBeNull()->and(array_column($shown['carrier_label']['accounts'], 'carrier_key'))->toBe(['test-parcel'])->and($shown['carrier_label']['accounts'][0])->needs_weight->toBeTrue()->needs_size->toBeFalse()
        ->and(fn () => CarrierShipping::returnLabel($return, ['account' => $account->public_id]))->toThrow(RuntimeException::class, 'RTN-1 has no weight. Give it here.')
        ->and(fn () => CarrierShipping::returnLabel($return, ['account' => 'nobody']))->toThrow(RuntimeException::class, 'Choose a connected carrier');
    $return = CarrierShipping::returnLabel($return, ['account' => $account->public_id, 'service' => 'economy', 'parcels' => [['weight' => 1.5]]]);
    $label  = SalesReturns::show($return)['carrier_label'];
    $asked  = ($this->calls)('returnLabel')[0][2];
    expect($return->method)->toBe('carrier')->and(data_get($return->meta, 'tracking_number'))->toStartWith('RTN')->and(data_get($return->meta, 'carrier'))->toBe('Test Parcel')
        ->and($label['label'])->carrier->toBe('Test Parcel')->service->toBe('Economy')->price->toBe(900)->currency->toBe('EUR')->can_void->toBeTrue()->and($label['label']['documents'])->toHaveCount(1)->and($label['accounts'])->toBe([])
        ->and($label['label'])->not->toHaveKey('account_uuid')
        ->and($asked->isReturn)->toBeTrue()->and($asked->from->line1)->toBe('10 Bayfront Avenue')->and($asked->to->line1)->toBe('1 Dock Road')->and($asked->parcels[0]->items[0]->quantity)->toBe(2)->and($asked->reference)->toBe($return->uuid)
        // what customs asks of goods going out it asks of goods coming back
        ->and($asked->parcels[0]->items[0])->hsCode->toBe('8481.80')->origin->toBe('DE')->and($asked->parcels[0]->description)->not->toBeNull()->and($asked->incoterm)->toBeNull();
    // asked again, the same label
    CarrierShipping::returnLabel($return->fresh(), ['account' => $account->public_id, 'parcels' => [['weight' => 1.5]]]);
    expect(($this->calls)('returnLabel'))->toHaveCount(1);
    $paper = CarrierShipping::document($label['label']['documents'][0]['id'], null, $return);
    expect(CarrierShipping::file($paper, $return->number)['content'])->toBe('return label');

    $voided = CarrierShipping::voidReturnLabel($return->fresh());
    $after  = SalesReturns::show($voided)['carrier_label'];
    expect(($this->calls)('cancel'))->toHaveCount(1)->and($after['label']['voided_at'])->not->toBeNull()->and($after['label']['documents'])->toBe([])->and($after['accounts'])->toHaveCount(1)->and(data_get($voided->meta, 'tracking_number'))->toBeNull();
    $second = CarrierShipping::returnLabel($voided, ['account' => $account->public_id, 'parcels' => [['weight' => 1.5]]]);
    expect(($this->calls)('returnLabel'))->toHaveCount(2)->and(($this->calls)('returnLabel')[1][2]->reference)->toBe("{$return->uuid}-1")->and(SalesReturns::show($second)['carrier_label']['label']['voided_at'] ?? null)->toBeNull();
});

test('carriers: connecting needs the settings permission, buying a label the shipping one, a return label the returns one', function () {
    Carriers::register(FakeParcelCarrier::class);
    $account = ($this->connect)('test-parcel');
    [$order] = ($this->packed)();
    [$sold]  = ($this->packed)();
    Shipping::ship($sold, ['method' => 'pickup']);
    $line   = SalesReturns::form($sold->fresh())['lines'][0];
    $return = SalesReturns::create($sold->fresh(), ['lines' => [['item_uuid' => $line['item_uuid'], 'lot' => $line['lot'], 'quantity' => 1, 'reason' => 'faulty']]]);
    $rate   = ($this->rates)($order)['rates'][0];
    ($this->person)();
    expect(fn () => ($this->connect)('test-parcel', ['name' => 'Another']))->toThrow(RuntimeException::class, 'permission')
        ->and(fn () => CarrierAccounts::save(['is_enabled' => false], $account->public_id))->toThrow(RuntimeException::class, 'permission')
        ->and(fn () => CarrierAccounts::test($account))->toThrow(RuntimeException::class, 'permission')
        ->and(fn () => CarrierAccounts::remove($account->public_id))->toThrow(RuntimeException::class, 'permission')
        ->and(CarrierAccounts::page()['refusal'])->toContain('permission')
        ->and(fn () => ($this->rates)($order))->toThrow(RuntimeException::class, 'permission')
        ->and(fn () => Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']]))->toThrow(RuntimeException::class, 'permission')
        ->and(fn () => CarrierShipping::returnLabel($return, ['account' => $account->public_id, 'parcels' => [['weight' => 1]]]))->toThrow(RuntimeException::class, 'permission')
        ->and(($this->calls)('book'))->toBe([])->and(Shipment::where('sales_order_uuid', $order->uuid)->count())->toBe(0);

    allow('ship sales-order', $this->user);
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => $rate['id']]);
    expect($shipment->carrier_state)->toBe('booked')
        ->and(fn () => CarrierShipping::returnLabel($return, ['account' => $account->public_id, 'parcels' => [['weight' => 1]]]))->toThrow(RuntimeException::class, 'permission')
        ->and(fn () => ($this->connect)('test-parcel', ['name' => 'Another']))->toThrow(RuntimeException::class, 'permission');
    allow('return sales-order', $this->user);
    allow('update setting', $this->user);
    expect(data_get(CarrierShipping::returnLabel($return, ['account' => $account->public_id, 'parcels' => [['weight' => 1]]])->meta, 'carrier_label.reference'))->toStartWith('RT-')
        ->and(($this->connect)('test-parcel', ['name' => 'Another'])->status)->toBe('connected');
});

test('carriers: a carrier without rates is booked at what it charges afterwards', function () {
    Carriers::register(new class extends FakeParcelCarrier {
        protected string $key  = 'test-flat';
        protected string $name = 'Test Flat';

        public function profile(): Fleetbase\Carriers\CarrierProfile
        {
            return new Fleetbase\Carriers\CarrierProfile('test-flat', 'Test Flat', 'parcel', ['book', 'labels'], [Fleetbase\Carriers\Field::secret('api_secret', 'Key')->required()], [['code' => 'std', 'name' => 'Standard']]);
        }
    });
    CarrierAccounts::save(['carrier' => 'test-flat', 'values' => ['api_secret' => 'right']]);
    [$order] = ($this->packed)();
    $found   = ($this->rates)($order);
    expect($found['rates'])->toHaveCount(1)->and($found['rates'][0])->price->toBeNull()->service->toBe('std')->service_name->toBe('Standard')->has_rates->toBeFalse()->and(($this->calls)('rates'))->toBe([]);
    $shipment = Shipping::ship($order, ['method' => 'carrier', 'rate' => $found['rates'][0]['id']]);
    $shown    = Shipping::show($shipment)['booking'];
    // the booking came back with the price
    expect((int) $shipment->price)->toBe(0)->and($shipment->carrier_state)->toBe('booked')->and($shown)->can_void->toBeFalse()->can_track->toBeFalse()
        ->and(fn () => CarrierShipping::void($shipment))->toThrow(RuntimeException::class, 'does not cancel bookings from here')
        ->and(fn () => CarrierTracking::poll($shipment))->toThrow(RuntimeException::class, 'cannot be asked');
});
