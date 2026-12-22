<?php

use Fleetbase\Pallet\Support\PalletSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company]);
    DB::table('companies')->insert(['uuid' => $this->company, 'name' => 'Fleetbase', 'currency' => 'SGD']);
});

test('Pallet uses the organization’s currency until it has one of its own', function () {
    expect(PalletSettings::currency())->toBe('SGD');

    // another setting is saved: nothing pins the currency
    PalletSettings::save(['counts' => ['tolerance' => 3]]);
    DB::table('companies')->where('uuid', $this->company)->update(['currency' => 'MYR']);
    expect(PalletSettings::currency())->toBe('MYR')->and(PalletSettings::get('general.own_currency'))->toBeNull();

    PalletSettings::save(['general' => ['own_currency' => 'eur']]);
    expect(PalletSettings::currency())->toBe('EUR')->and(PalletSettings::get('counts.tolerance'))->toBe(3);

    PalletSettings::save(['general' => ['own_currency' => null]]);
    expect(PalletSettings::currency())->toBe('MYR');
});

test('the default that used to be stored with every save is not a choice', function () {
    Fleetbase\Models\Setting::configureCompany(PalletSettings::KEY, ['general' => ['currency' => 'USD']]);
    expect(PalletSettings::currency())->toBe('SGD');

    Fleetbase\Models\Setting::configureCompany(PalletSettings::KEY, ['general' => ['currency' => 'EUR']]);
    expect(PalletSettings::currency())->toBe('EUR');
});

test('whether approvers are told is kept', function () {
    PalletSettings::save(['notifications' => ['adjustment_pending' => ['console' => false]]]);

    expect(PalletSettings::get('notifications.adjustment_pending.console'))->toBeFalse()
        ->and(PalletSettings::get('notifications.adjustment_pending.to'))->toBe('approvers');
});
