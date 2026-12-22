<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Support\PalletSettings;
use Illuminate\Support\Facades\DB;

/**
 * What a company has set up, for the first-run checklist: each step's facts, so a
 * half-set-up company sees what is missing (no default warehouse, a supplier with no
 * products, stock received but never put away) rather than a row of ticks.
 */
class SetupController extends Controller
{
    public function show()
    {
        $company = session('company');
        $count   = fn (string $table, ?callable $where = null) => (int) DB::table($table)->where('company_uuid', $company)->whereNull('deleted_at')->when($where, $where)->count();

        $default   = PalletSettings::get('general.default_warehouse_uuid');
        $locations = DB::table('pallet_bin_locations as l')
            ->join('pallet_warehouses as w', 'w.uuid', '=', 'l.warehouse_uuid')
            ->where('l.company_uuid', $company)->whereNull('l.deleted_at')
            ->selectRaw('w.name, count(*) as total')->groupBy('w.name')->pluck('total', 'name');

        $suppliers = DB::table('vendors as v')
            ->where('v.company_uuid', $company)->whereRaw('SUBSTR(v.public_id, 1, 9) = ?', ['supplier_'])->whereNull('v.deleted_at')
            ->selectRaw('v.name, (select count(*) from pallet_products p where p.supplier_uuid = v.uuid and p.deleted_at is null) as products')
            ->get();

        $received = DB::table('pallet_purchase_orders')->where('company_uuid', $company)->whereNull('deleted_at')->whereIn('status', ['received', 'partial'])->count();
        $stock    = DB::table('pallet_inventories')->where('company_uuid', $company)->whereNull('deleted_at')
            ->selectRaw('coalesce(sum(quantity), 0) as units, coalesce(sum(case when bin_location_uuid is null then quantity else 0 end), 0) as unbinned')->first();

        return response()->json([
            'warehouses'         => $count('pallet_warehouses'),
            'default_warehouse'  => $default ? DB::table('pallet_warehouses')->where('uuid', $default)->value('name') : null,
            'zones'              => $count('pallet_warehouse_zones'),
            'locations'          => (int) $locations->sum(),
            'location_warehouses'=> $locations->keys()->values(),
            'products'           => $count('pallet_products'),
            'without_reorder'    => $count('pallet_products', fn ($q) => $q->where(fn ($w) => $w->whereNull('reorder_point')->orWhere('reorder_point', 0))),
            'without_image'      => $count('pallet_products', fn ($q) => $q->whereNull('photo_uuid')),
            'suppliers'          => $suppliers->count(),
            'suppliers_linked'   => $suppliers->where('products', '>', 0)->count(),
            'unlinked_supplier'  => $suppliers->firstWhere('products', 0)?->name,
            'received_orders'    => $received,
            'units'              => (int) $stock->units,
            'unbinned'           => (int) $stock->unbinned,
            'scanners'           => 0,
        ]);
    }
}
