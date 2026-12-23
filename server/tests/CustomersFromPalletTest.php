<?php

use Fleetbase\FleetOps\Models\Contact;
use Fleetbase\Pallet\Http\Controllers\SellingController;
use Fleetbase\Pallet\Http\Middleware\RequirePermission;
use Fleetbase\Pallet\Support\Customers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Customers made from a sales order: kept as Fleet-Ops contacts through Fleet-Ops' own model,
 * with their address as a place of theirs, found by the picker at once, and corrected later.
 */
beforeEach(function () {
    // what the real tables have and the test ones leave out
    foreach (['contacts' => ['place_uuid', 'notes'], 'places' => ['owner_uuid', 'owner_type', 'phone']] as $table => $columns) {
        foreach ($columns as $column) {
            Schema::hasColumn($table, $column) || Schema::table($table, fn ($blueprint) => $blueprint->text($column)->nullable());
        }
    }
    $this->company = (string) Str::uuid();
    session(['company' => $this->company, 'user' => null]);
    $this->ask = function (array $input = []) {
        $request = Request::create('/', 'POST', $input);
        $request->setLaravelSession(app('session.store'));

        return $request;
    };
    $this->why = fn ($response) => implode(' ', (array) ($response->getData(true)['errors'] ?? $response->getData(true)['error'] ?? []));
});

test('a customer made from Pallet is a Fleet-Ops customer with its address, and the picker finds it', function () {
    $asked = new SellingController();
    $made  = $asked->addCustomer(($this->ask)(['name' => '  Harbour Cafe ', 'email' => 'Orders@Harbour.test', 'phone' => '+65 6123 4567', 'note' => 'Deliveries before 10', 'type' => 'vendor', 'address' => ['line' => '12 Quay Road', 'line2' => 'Unit 3', 'city' => 'Singapore', 'postcode' => '049321', 'country' => 'SG']]))->getData(true);
    expect($made)->toMatchArray(['name' => 'Harbour Cafe', 'email' => 'orders@harbour.test', 'note' => 'Deliveries before 10', 'terms' => null])->and($made['places'])->toHaveCount(1)->and(array_map('strtolower', $made['places'][0]))->toMatchArray(['line' => '12 quay road', 'line2' => 'unit 3', 'city' => 'singapore', 'postcode' => '049321']);
    $contact = Contact::where('uuid', $made['uuid'])->first();
    expect($contact)->toBeInstanceOf(Contact::class)->and($contact->type)->toBe('customer')->and($contact->company_uuid)->toBe($this->company)->and($contact->public_id)->toStartWith('contact_')->and($contact->place_uuid)->toBe($made['places'][0]['uuid']);
    expect(DB::table('places')->where('uuid', $contact->place_uuid)->first())->owner_uuid->toBe($contact->uuid)->company_uuid->toBe($this->company);
    // the picker reads the same table
    $found = $asked->customers(($this->ask)(['query' => 'harbour']))->getData(true);
    expect(array_column($found, 'uuid'))->toBe([$made['uuid']]);
});

test('a customer needs a name, a real address, and an email nobody else has', function () {
    $asked = new SellingController();
    Customers::create(['name' => 'Harbour Cafe', 'email' => 'orders@harbour.test']);
    expect(($this->why)($asked->addCustomer(($this->ask)(['name' => ' ', 'email' => 'a@b.test']))))->toBe('Give the customer a name.')
        ->and(($this->why)($asked->addCustomer(($this->ask)(['name' => 'Pier Bar', 'email' => 'not-an-address']))))->toContain('is not an email address')
        ->and(($this->why)($asked->addCustomer(($this->ask)(['name' => 'Pier Bar', 'phone' => 'call me']))))->toContain('phone number')
        ->and(($this->why)($asked->addCustomer(($this->ask)(['name' => 'Harbour Two', 'email' => 'ORDERS@harbour.test']))))->toContain('Harbour Cafe already has the address');
    expect(Contact::where('company_uuid', $this->company)->count())->toBe(1);
    // no email and no address is a customer all the same, and another organization may use the address
    expect(Customers::create(['name' => 'Walk-in'])['places'])->toBe([]);
    session(['company' => (string) Str::uuid()]);
    expect(Customers::create(['name' => 'Harbour Cafe', 'email' => 'orders@harbour.test'])['email'])->toBe('orders@harbour.test');
});

test('a customer’s contact details are corrected from the order, and only customers of this organization', function () {
    $asked = new SellingController();
    $made  = Customers::create(['name' => 'Harbour Cafe', 'email' => 'orders@harbour.test', 'address' => ['line' => '12 Quay Road']]);
    $other = Customers::create(['name' => 'Pier Bar', 'email' => 'pier@bar.test']);
    $saved = $asked->saveCustomer(($this->ask)(['name' => 'Harbour Cafe Pte Ltd', 'email' => 'buying@harbour.test', 'phone' => '+6561234567', 'note' => 'Ask for Mei', 'address' => ['line' => '4 Dock Lane', 'city' => 'Singapore']]), $made['uuid'])->getData(true);
    expect($saved)->toMatchArray(['uuid' => $made['uuid'], 'name' => 'Harbour Cafe Pte Ltd', 'email' => 'buying@harbour.test', 'note' => 'Ask for Mei'])->and($saved['places'])->toHaveCount(2);
    // the first address stays the customer's own
    expect(Contact::where('uuid', $made['uuid'])->value('place_uuid'))->toBe($made['places'][0]['uuid']);
    expect(($this->why)($asked->saveCustomer(($this->ask)(['name' => 'Harbour Cafe', 'email' => 'pier@bar.test']), $made['uuid'])))->toContain('Pier Bar already has the address')
        ->and($asked->saveCustomer(($this->ask)(['name' => 'Harbour Cafe', 'email' => 'buying@harbour.test']), $made['uuid'])->getStatusCode())->toBe(200);
    session(['company' => (string) Str::uuid()]);
    expect(($this->why)($asked->saveCustomer(($this->ask)(['name' => 'Taken over']), $other['uuid'])))->toBe('That customer could not be found.');
    expect(RequirePermission::needed('POST', 'sales-orders/customers'))->toBe('create sales-order')->and(RequirePermission::needed('PUT', "sales-orders/customers/{$other['uuid']}"))->toBe('update sales-order');
});

test('without Fleet-Ops there is nowhere to keep a customer, and it says so', function () {
    Schema::rename('contacts', 'contacts_away');
    try {
        expect(Customers::unavailable())->toContain('Fleet-Ops')->and(($this->why)((new SellingController())->addCustomer(($this->ask)(['name' => 'Harbour Cafe']))))->toContain('Install Fleet-Ops to add customers');
    } finally {
        Schema::rename('contacts_away', 'contacts');
    }
    expect(Customers::unavailable())->toBeNull();
});
