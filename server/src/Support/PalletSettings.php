<?php

namespace Fleetbase\Pallet\Support;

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
            'currency'               => 'USD',
            'date_format'            => 'MMM d, yyyy HH:mm',
            'unit_of_measure'        => 'each',
            'timezone'               => null,
        ],
        'warehouses' => [
            'put_away'        => 'suggest',
            'unbinned'        => 'allow_flag',
            'location_naming' => '{aisle}-{rack}-{level}',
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
        ],
        'adjustments' => [
            'approval_above'       => 50,
            'approval_above_value' => 50000,
            'approver'             => 'warehouse_manager',
            'reason_codes'         => ['Damaged', 'Lost', 'Found', 'Correction', 'Write-off', 'Expired'],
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
        'receiving' => [
            'qc_quarantine'   => false,
            'short_receipts'  => 'keep_open',
            'default_putaway' => 'suggested',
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
            'transfer_short'     => ['console' => true, 'email' => false, 'to' => 'requester'],
        ],
        'storefront' => [
            'push_availability' => true,
            'hide_when_out'     => false,
            'reserve_on_order'  => true,
            'match_by'          => 'sku',
        ],
    ];

    /** Settings some screen or model reads today; everything else is stored only. */
    public const APPLIED = [
        'general.default_warehouse_uuid',
        'general.currency',
        'reservations.hold_expiry_hours',
        'counts.every_days',
        'counts.tolerance',
        'counts.blind',
        'notifications.transfer_short',
        'adjustments.approval_above',
        'adjustments.approval_above_value',
        'adjustments.reason_codes',
        'labels.barcode_prefix',
        'catalog.new_status',
        'catalog.sku_pattern',
    ];

    public static function all(?string $companyUuid = null): array
    {
        $stored = $companyUuid ? Setting::lookupForCompany($companyUuid, self::KEY, []) : Setting::lookupFromCompany(self::KEY, []);

        return array_replace_recursive(self::DEFAULTS, is_array($stored) ? $stored : []);
    }

    public static function get(string $key, $default = null, ?string $companyUuid = null)
    {
        return data_get(self::all($companyUuid), $key, $default);
    }

    /** Keeps only known keys, so a typo cannot store a setting nothing reads. */
    public static function save(array $values): array
    {
        $clean = [];
        foreach (Arr::dot(self::DEFAULTS) as $key => $_) {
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
        Arr::set($merged, 'adjustments.reason_codes', Arr::get($clean, 'adjustments.reason_codes', Arr::get($merged, 'adjustments.reason_codes')));
        Setting::configureCompany(self::KEY, $merged);

        return $merged;
    }
}
