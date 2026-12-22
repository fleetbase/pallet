<?php

use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Numbers;
use Fleetbase\Pallet\Support\PalletSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->company = (string) Str::uuid();
    session(['company' => $this->company]);
    DB::table('companies')->insert(['uuid' => $this->company, 'name' => 'Fleetbase', 'currency' => 'SGD']);
    $this->from     = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Settings A', 'code' => 'SA-' . uniqid()]);
    $this->to       = Warehouse::create(['company_uuid' => $this->company, 'name' => 'Settings B', 'code' => 'SB-' . uniqid()]);
    $this->transfer = fn (?string $company = null) => StockTransfer::create(['company_uuid' => $company ?? $this->company, 'from_warehouse_uuid' => $this->from->uuid, 'to_warehouse_uuid' => $this->to->uuid, 'status' => 'pending']);
});

test('settings numbers: a transfer takes the next number of the pattern in the settings', function () {
    $stamp = now()->format('ym');
    $first = ($this->transfer)()->transfer_number;

    expect($first)->toMatch('/^TR-' . $stamp . '-\d{4}$/');
    expect(($this->transfer)()->transfer_number)->toBe('TR-' . $stamp . '-' . str_pad((string) ((int) substr($first, -4) + 1), 4, '0', STR_PAD_LEFT));

    PalletSettings::save(['numbers' => ['transfer' => 'MOVE/{yyyy}/{seq:3}']]);
    expect(($this->transfer)()->transfer_number)->toBe('MOVE/' . now()->format('Y') . '/001')
        ->and(($this->transfer)()->transfer_number)->toBe('MOVE/' . now()->format('Y') . '/002');
});

test('settings numbers: a number somebody gave a transfer is kept', function () {
    $transfer = StockTransfer::create(['company_uuid' => $this->company, 'transfer_number' => 'MINE-1', 'from_warehouse_uuid' => $this->from->uuid, 'to_warehouse_uuid' => $this->to->uuid]);

    expect($transfer->transfer_number)->toBe('MINE-1');
});

test('settings numbers: a number another organization already has is passed over', function () {
    PalletSettings::save(['numbers' => ['transfer' => 'SHARED-{seq:2}']]);
    $other = (string) Str::uuid();
    Fleetbase\Models\Setting::configure("company.{$other}." . PalletSettings::KEY, ['numbers' => ['transfer' => 'SHARED-{seq:2}']]);
    $theirs = ($this->transfer)($other)->transfer_number;

    expect($theirs)->toBe('SHARED-01')->and(($this->transfer)()->transfer_number)->toBe('SHARED-02');
});

test('settings numbers: a pattern without a counter still gives every document its own number', function () {
    PalletSettings::save(['numbers' => ['transfer' => 'T{yy}']]);
    $one = ($this->transfer)()->transfer_number;
    $two = ($this->transfer)()->transfer_number;

    expect($one)->toMatch('/^T\d{2}-[A-Z0-9]{6}$/')->and($two)->not->toBe($one);
});

test('settings numbers: a cycle count takes the next number of its pattern', function () {
    $count = CycleCount::create(['company_uuid' => $this->company, 'warehouse_uuid' => $this->from->uuid, 'status' => 'pending', 'type' => 'full']);
    expect($count->count_number)->toMatch('/^CC-' . now()->format('ym') . '-\d{4}$/');

    PalletSettings::save(['numbers' => ['cycle_count' => 'COUNT-{dd}{mm}{yy}-{seq}']]);
    $at = Carbon::parse('2026-03-09');
    expect(Numbers::next('cycle_count', new CycleCount(['company_uuid' => $this->company]), 'count_number', $at))->toBe('COUNT-090326-1');
});

test('settings: every setting marked as used is one that exists', function () {
    $known = PalletSettings::all();
    foreach (PalletSettings::APPLIED as $key) {
        expect(Illuminate\Support\Arr::has($known, $key))->toBeTrue("{$key} is marked as used and is not a setting");
    }
});
