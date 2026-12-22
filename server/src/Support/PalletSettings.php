<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Company;
use Fleetbase\Models\Setting;
use Illuminate\Support\Arr;

/**
 * Company-wide Pallet settings: one stored document per company under
 * `company.{uuid}.pallet.settings`, read over the defaults below. A setting only
 * changes behaviour where a screen or model reads it; APPLIED lists those, and the
 * settings screen marks the rest as stored but not used yet rather than implying
 * they already do something.
 */
class PalletSettings
{
    public const KEY = 'pallet.settings';

    public const DEFAULTS = [
        'general' => [
            'default_warehouse_uuid' => null,
            // null: the organization's currency. Read it with `general.currency`, which is never null
            'own_currency'           => null,
            'date_format'            => 'MMM d, yyyy HH:mm',
            'unit_of_measure'        => 'each',
            'timezone'               => null,
        ],
        'warehouses' => [
            'put_away'        => 'suggest',
            'unbinned'        => 'allow_flag',
            'location_naming' => '{aisle}-{rack}-{level}',
            'capacity_unit'   => 'units',
        ],
        'reservations' => [
            'hold_expiry_hours' => null,
            'allocate'          => 'oldest_first',
            'on_fulfil'         => 'release',
            'release_stale'     => false,
        ],
        'counts' => [
            'every_days'     => 30,
            'tolerance'      => 2,
            'who_counts'     => 'rotate',
            'blind'          => true,
            'count_unbinned' => true,
            // how often each class is counted; nothing is planned until somebody turns it on
            'programme'      => ['on' => false, 'classes' => ['A' => 30, 'B' => 90, 'C' => 365], 'lead_days' => 2, 'warehouses' => [], 'blind' => true, 'freeze' => true],
        ],
        'adjustments' => [
            'approval_above'       => 50,
            'approval_above_value' => 50000,
            'reason_codes'         => ['Damaged', 'Lost', 'Found', 'Correction', 'Write-off', 'Expired'],
            // what a reason asks for: [{ code, direction, evidence, approval }]; a reason without one follows the limits
            'reason_rules'         => [],
            'hold_while_waiting'   => true,
            'lock_direct'          => true,
        ],
        'reorder' => [
            'reorder_point'    => null,
            'reorder_quantity' => null,
            'suggest_from'     => 'reorder_point_and_backorders',
        ],
        'numbers' => [
            'purchase_order' => 'PO-{yy}{mm}-{seq:4}',
            'sales_order'    => 'SO-{yy}{mm}-{seq:4}',
            'transfer'       => 'TR-{yy}{mm}-{seq:4}',
            'cycle_count'    => 'CC-{yy}{mm}-{seq:4}',
        ],
        'purchasing' => [
            // `rules` null: the ones PurchaseApprovals starts with
            'approval' => ['rules' => null, 'again_over' => 5, 'expires_days' => 14, 'by_email' => false, 'rates' => []],
            'taxes'    => [],
            'pdf'      => ['company_name' => null, 'address' => null, 'tax_number' => null, 'footer' => null, 'show_logo' => true],
            'email'    => ['reply_to' => null, 'subject' => null, 'message' => null, 'cc_buyer' => true, 'ask_confirm' => true],
        ],
        'sales' => [
            // what happens to units nobody has when an order is allocated: ask, backorder or cancel
            'short_rule'     => 'ask',
            // days a lot must have left when it ships, unless the customer or the order asks for more
            'min_shelf_days' => 30,
            // units one person may reserve for an order before somebody with approve sales-order has to agree
            'reserve_limit'  => 100,
            // hours a customer has to answer about a substitute
            'reply_hours'    => 48,
            // [{ name, discount }]: percent off what a product sells for
            'price_lists'    => [],
        ],
        'receiving' => [
            'qc_quarantine'   => false,
            'short_receipts'  => 'keep_open',
            'default_putaway' => 'suggested',
            // percent over the order a line may go without somebody accepting it; a supplier's own comes first
            'over_tolerance'  => 5,
            // days a product must still have on arrival, unless the product says its own
            'min_shelf_days'  => null,
            // hide how many are expected from receivers
            'blind'           => false,
            'damage_reasons'  => ['Crushed corner', 'Wet', 'Broken', 'Torn packaging', 'Wrong temperature', 'Other'],
            'landed_by'       => 'value',
            // close orders this many days after everything came, with nothing left to settle
            'auto_close_days' => null,
        ],
        'fulfilment' => [
            'stations'         => ['Pack station 1'],
            // sizes in centimetres, what the empty box weighs in kilograms
            'boxes'            => [
                ['name' => 'Box S', 'length' => 30, 'width' => 20, 'height' => 15, 'weight' => 0.2],
                ['name' => 'Box M', 'length' => 40, 'width' => 30, 'height' => 30, 'weight' => 0.4],
                ['name' => 'Box L', 'length' => 60, 'width' => 40, 'height' => 30, 'weight' => 0.7],
                ['name' => 'Pallet', 'length' => 120, 'width' => 100, 'height' => 120, 'weight' => 20],
            ],
            // percent a carton may weigh more or less than its contents before somebody with approve sales-order is asked
            'weight_tolerance' => 5,
            // when an own-fleet shipment leaves stock: `collection` or `now`
            'stock_leaves'     => 'collection',
            'return_days'      => 30,
            // percent kept back on goods that come back unopened because they were not needed
            'restocking_fee'   => 10,
            'settle_as'        => 'credit_note',
            // printed at the foot of the packing slip
            'slip_note'        => null,
        ],
        'labels' => [
            'product_label'  => '100x50',
            'location_label' => '100x50',
            'barcode'        => 'code128',
            'barcode_prefix' => null,
        ],
        'catalog' => [
            'new_status'  => 'active',
            'sku_pattern' => '{category}-{seq:4}',
        ],
        'scanner' => [
            'picker_pins'    => false,
            'lock_warehouse' => true,
        ],
        'notifications' => [
            'low_stock'          => ['console' => true, 'email' => false, 'to' => 'warehouse_managers'],
            'po_late'            => ['console' => true, 'email' => false, 'to' => 'assignee'],
            'lot_expiring'       => ['console' => true, 'email' => false, 'to' => 'warehouse_managers'],
            'adjustment_pending' => ['console' => true, 'email' => false, 'to' => 'approvers'],
            'purchase_approval'  => ['console' => true, 'email' => false, 'to' => 'approvers'],
            'transfer_short'     => ['console' => true, 'email' => false, 'to' => 'requester'],
        ],
    ];

    /** Settings some screen or model reads today; everything else is stored only. */
    public const APPLIED = [
        'general.default_warehouse_uuid',
        'general.currency',
        'general.own_currency',
        'general.unit_of_measure',
        'general.timezone',
        'warehouses.capacity_unit',
        'reservations.hold_expiry_hours',
        'counts.every_days',
        'counts.tolerance',
        'counts.blind',
        'counts.programme',
        'notifications.transfer_short.console',
        'notifications.transfer_short.email',
        'adjustments.approval_above',
        'adjustments.approval_above_value',
        'adjustments.reason_codes',
        'adjustments.reason_rules',
        'adjustments.hold_while_waiting',
        'notifications.adjustment_pending.console',
        'notifications.adjustment_pending.email',
        'notifications.purchase_approval.console',
        'notifications.purchase_approval.email',
        'numbers.purchase_order',
        'numbers.sales_order',
        'numbers.transfer',
        'numbers.cycle_count',
        'sales.short_rule',
        'sales.min_shelf_days',
        'sales.reserve_limit',
        'sales.reply_hours',
        'sales.price_lists',
        'purchasing.approval.rules',
        'purchasing.approval.again_over',
        'purchasing.approval.expires_days',
        'purchasing.approval.by_email',
        'purchasing.approval.rates',
        'purchasing.taxes',
        'purchasing.pdf',
        'purchasing.email',
        'receiving.short_receipts',
        'receiving.default_putaway',
        'receiving.over_tolerance',
        'receiving.min_shelf_days',
        'receiving.blind',
        'receiving.damage_reasons',
        'receiving.landed_by',
        'receiving.auto_close_days',
        'fulfilment.stations',
        'fulfilment.boxes',
        'fulfilment.weight_tolerance',
        'fulfilment.stock_leaves',
        'fulfilment.return_days',
        'fulfilment.restocking_fee',
        'fulfilment.settle_as',
        'fulfilment.slip_note',
        'labels.product_label',
        'labels.barcode_prefix',
        'catalog.new_status',
        'catalog.sku_pattern',
    ];

    /** Pallet's own settings with those other extensions keep here. */
    public static function defaults(): array
    {
        return self::DEFAULTS + Extensions::all(Extensions::SETTINGS);
    }

    public static function all(?string $companyUuid = null): array
    {
        $stored = $companyUuid ? Setting::lookupForCompany($companyUuid, self::KEY, []) : Setting::lookupFromCompany(self::KEY, []);

        $all = array_replace_recursive(self::defaults(), is_array($stored) ? $stored : []);
        // lists are whole: merging by position would bring back a default somebody took off
        foreach (['fulfilment.stations', 'fulfilment.boxes'] as $key) {
            Arr::has((array) $stored, $key) && Arr::set($all, $key, array_values((array) Arr::get($stored, $key)));
        }

        // Saving any setting used to store the old default, USD, next to it: that one was never a choice.
        $own                            = data_get($stored, 'general.own_currency') ?: (($old = data_get($stored, 'general.currency')) && $old !== 'USD' ? $old : null);
        $all['general']['own_currency'] = $own;
        $all['general']['currency']     = $own ?: self::companyCurrency($companyUuid);

        return $all;
    }

    /** The organization's currency, which Pallet uses unless it has one of its own. */
    public static function companyCurrency(?string $companyUuid = null): string
    {
        $currency = Company::where('uuid', $companyUuid ?: session('company'))->value('currency');

        return strtoupper(trim((string) $currency)) ?: 'USD';
    }

    public static function currency(?string $companyUuid = null): string
    {
        return self::all($companyUuid)['general']['currency'];
    }

    public static function get(string $key, $default = null, ?string $companyUuid = null)
    {
        return data_get(self::all($companyUuid), $key, $default);
    }

    /** Keeps only known keys, so a typo cannot store a setting nothing reads. */
    public static function save(array $values): array
    {
        $clean = [];
        foreach (Arr::dot(self::defaults()) as $key => $_) {
            if (Arr::has($values, $key)) {
                Arr::set($clean, $key, Arr::get($values, $key));
            }
        }
        // list-valued settings are dotted to their indexes above; keep them whole
        foreach (['adjustments.reason_codes'] as $key) {
            if (Arr::has($values, $key)) {
                Arr::set($clean, $key, array_values(array_filter((array) Arr::get($values, $key), 'strlen')));
            }
        }
        $merged = array_replace_recursive(self::all(), $clean);
        if (Arr::has($values, 'general.own_currency') || Arr::has($values, 'general.currency')) {
            $own = strtoupper(trim((string) Arr::get($values, Arr::has($values, 'general.own_currency') ? 'general.own_currency' : 'general.currency')));
            Arr::set($merged, 'general.own_currency', strlen($own) === 3 && $own !== self::companyCurrency() ? $own : null);
        }
        // worked out on reading, so it follows the organization
        Arr::forget($merged, 'general.currency');
        if (Arr::has($values, 'counts.programme.warehouses')) {
            Arr::set($merged, 'counts.programme.warehouses', array_values(array_filter((array) Arr::get($values, 'counts.programme.warehouses'), 'strlen')));
        }
        if (Arr::has($values, 'adjustments.reason_rules')) {
            $allowed = ['direction' => ['decrease', 'increase', 'set', 'either'], 'evidence' => ['none', 'note', 'photo', 'reference'], 'approval' => ['limit', 'always', 'never']];
            $rules   = collect((array) Arr::get($values, 'adjustments.reason_rules'))->filter(fn ($rule) => trim((string) ($rule['code'] ?? '')) !== '')->unique(fn ($rule) => mb_strtolower(trim($rule['code'])))
                ->map(fn ($rule) => ['code' => trim($rule['code'])] + collect($allowed)->map(fn ($words, $key) => in_array($rule[$key] ?? null, $words, true) ? $rule[$key] : ($key === 'direction' ? 'either' : $words[0]))->all())->values()->all();
            Arr::set($merged, 'adjustments.reason_rules', $rules);
            $clean['adjustments']['reason_codes'] ??= array_column($rules, 'code');
        }
        $number = fn ($value) => max(0, round((float) $value, 6));
        if (Arr::has($values, 'purchasing.approval.rules')) {
            Arr::set($merged, 'purchasing.approval.rules', PurchaseApprovals::clean((array) Arr::get($values, 'purchasing.approval.rules')));
        }
        if (Arr::has($values, 'purchasing.approval.rates')) {
            Arr::set($merged, 'purchasing.approval.rates', collect((array) Arr::get($values, 'purchasing.approval.rates'))->map(fn ($row) => ['currency' => strtoupper(substr(trim((string) data_get($row, 'currency')), 0, 3)), 'rate' => $number(data_get($row, 'rate'))])->filter(fn ($row) => strlen($row['currency']) === 3 && $row['rate'] > 0)->unique('currency')->values()->all());
        }
        if (Arr::has($values, 'purchasing.taxes')) {
            Arr::set($merged, 'purchasing.taxes', collect((array) Arr::get($values, 'purchasing.taxes'))->map(fn ($row) => ['name' => trim((string) data_get($row, 'name')), 'rate' => min(100, $number(data_get($row, 'rate')))])->filter(fn ($row) => $row['name'] !== '')->unique('name')->values()->all());
        }
        if (Arr::has($values, 'sales.price_lists')) {
            Arr::set($merged, 'sales.price_lists', collect((array) Arr::get($values, 'sales.price_lists'))->map(fn ($row) => ['name' => trim((string) data_get($row, 'name')), 'discount' => min(100, $number(data_get($row, 'discount')))])->filter(fn ($row) => $row['name'] !== '')->unique('name')->values()->all());
        }
        Arr::set($merged, 'adjustments.reason_codes', Arr::get($clean, 'adjustments.reason_codes', Arr::get($merged, 'adjustments.reason_codes')));
        if (Arr::has($values, 'receiving.damage_reasons')) {
            Arr::set($merged, 'receiving.damage_reasons', array_values(array_unique(array_filter(array_map('trim', (array) Arr::get($values, 'receiving.damage_reasons')), 'strlen'))));
        }
        if (Arr::has($values, 'fulfilment.stations')) {
            Arr::set($merged, 'fulfilment.stations', array_values(array_unique(array_filter(array_map('trim', (array) Arr::get($values, 'fulfilment.stations')), 'strlen'))));
        }
        if (Arr::has($values, 'fulfilment.boxes')) {
            Arr::set($merged, 'fulfilment.boxes', collect((array) Arr::get($values, 'fulfilment.boxes'))->map(fn ($box) => ['name' => trim((string) data_get($box, 'name'))] + collect(['length', 'width', 'height', 'weight'])->mapWithKeys(fn ($key) => [$key => $number(data_get($box, $key))])->all())->filter(fn ($box) => $box['name'] !== '')->unique('name')->values()->all());
        }
        Setting::configureCompany(self::KEY, $merged);

        return self::all();
    }
}
