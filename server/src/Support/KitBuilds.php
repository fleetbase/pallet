<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\KitBuild;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductKitComponent;
use Fleetbase\Pallet\Models\StockTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The document around building and breaking kits: what it will take, what it cost, and posting it. */
class KitBuilds
{
    /** What a build needs and where it would come from, the oldest lot first. */
    public static function plan(Product $kit, int $quantity, string $warehouse): array
    {
        $lines = ProductKitComponent::with('componentProduct')->where('kit_product_uuid', $kit->uuid)->orderBy('sort_order')->get()->filter(fn ($row) => $row->componentProduct)->map(function ($part) use ($quantity, $warehouse) {
            $product = $part->componentProduct;
            $rows    = self::free($product->uuid, $warehouse);
            $need    = (int) $part->quantity * $quantity;
            $free    = (int) $rows->sum('available_quantity');
            $left    = $need;
            $from    = [];
            foreach ($rows as $row) {
                if ($left <= 0) {
                    break;
                }
                $take   = min($left, (int) $row->available_quantity);
                $from[] = ['row' => $row->uuid, 'location' => $row->binLocation?->bin_number, 'lot' => $row->lot_number ?: $row->batch?->batch_number, 'quantity' => $take, 'cost' => $row->unit_cost ?? $product->unit_cost];
                $left -= $take;
            }
            $first  = $rows->first();
            $source = $from[0] ?? ['location' => $first?->binLocation?->bin_number, 'lot' => $first?->lot_number];
            $priced = collect($from)->whereNotNull('cost');

            return [
                'product_uuid' => $product->uuid, 'product_id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'per_kit' => (int) $part->quantity,
                'need'         => $need, 'free' => $free, 'on_hand' => (int) Inventory::where('product_uuid', $product->uuid)->where('warehouse_uuid', $warehouse)->sum('quantity'), 'builds' => intdiv(max(0, $free), max(1, (int) $part->quantity)), 'short' => max(0, $need - $free), 'from' => $from, 'location' => $source['location'] ?? null, 'lot' => $source['lot'] ?? null, 'more' => max(0, count($from) - 1),
                'unit_cost'    => $priced->isNotEmpty() ? round($priced->sum(fn ($one) => $one['cost'] * $one['quantity']) / $priced->sum('quantity'), 4) : ($product->unit_cost !== null ? (float) $product->unit_cost : null),
                'reserved_for' => $free < $need ? DB::table('pallet_inventory_reservations as r')->leftJoin('pallet_sales_orders as o', 'o.uuid', '=', 'r.sales_order_uuid')->where('r.product_uuid', $product->uuid)->where('r.warehouse_uuid', $warehouse)->where('r.status', 'active')->whereNull('r.deleted_at')->get([DB::raw('coalesce(o.order_number, r.held_for, r.number) as name'), 'r.quantity'])->map(fn ($hold) => ['name' => $hold->name, 'quantity' => (int) $hold->quantity])->all() : [],
            ];
        })->values();
        $known = $lines->isNotEmpty() && $lines->every(fn ($line) => $line['unit_cost'] !== null);
        $least = $lines->sortBy('builds')->first();
        $other = $least && $least['short'] > 0 ? Inventory::with('warehouse')->where('company_uuid', session('company'))->where('product_uuid', $least['product_uuid'])->where('warehouse_uuid', '!=', $warehouse)->where('status', 'active')->where('available_quantity', '>', 0)->get()->groupBy('warehouse_uuid')->map(fn ($rows) => ['uuid' => $rows[0]->warehouse_uuid, 'name' => $rows[0]->warehouse?->name, 'units' => (int) $rows->sum('available_quantity')])->sortByDesc('units')->first() : null;

        return [
            'lines'      => $lines->all(), 'buildable' => (int) ($least['builds'] ?? 0), 'limited_by' => $least, 'elsewhere' => $other,
            'parts_cost' => $known ? round($lines->sum(fn ($line) => $line['unit_cost'] * $line['per_kit']), 2) : null,
            'unpriced'   => $lines->whereNull('unit_cost')->pluck('name')->values(),
            'locations'  => Inventory::with('binLocation')->where('product_uuid', $kit->uuid)->where('warehouse_uuid', $warehouse)->where('quantity', '>', 0)->orderByDesc('updated_at')->get()->map(fn ($row) => ['row' => $row->uuid, 'uuid' => $row->bin_location_uuid, 'name' => $row->binLocation?->bin_number, 'on_hand' => (int) $row->quantity, 'available' => (int) $row->available_quantity, 'at' => $row->updated_at?->toIso8601String()])->values(),
        ];
    }

    private static function free(string $product, string $warehouse): Collection
    {
        return Inventory::with(['binLocation', 'batch'])->where('company_uuid', session('company'))->where('product_uuid', $product)->where('warehouse_uuid', $warehouse)->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'active'))->where(fn ($query) => $query->whereNull('expiry_date_at')->orWhere('expiry_date_at', '>', now()))->where('available_quantity', '>', 0)->orderByRaw('case when expiry_date_at is null then 1 else 0 end, expiry_date_at, created_at')->get();
    }

    public static function save(?KitBuild $build, array $data): KitBuild
    {
        if ($build && $build->status === 'built') {
            throw new \RuntimeException("{$build->number} is already built.");
        }
        $kit  = Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $data['kit'] ?? null)->orWhere('public_id', $data['kit'] ?? null))->first();
        $row  = !empty($data['row']) ? Inventory::where('company_uuid', session('company'))->where('uuid', $data['row'])->first() : null;
        $site = Warehouses::find($data['warehouse'] ?? $row?->warehouse_uuid);
        if (!$kit?->is_kit) {
            throw new \RuntimeException($kit ? "{$kit->name} is not a kit." : 'Choose a kit.');
        }
        if ((int) ($data['quantity'] ?? 0) < 1) {
            throw new \RuntimeException('Enter how many kits.');
        }
        $bin = !empty($data['location']) ? BinLocation::where('warehouse_uuid', $site->uuid)->where(fn ($query) => $query->where('uuid', $data['location'])->orWhere('public_id', $data['location']))->first() : null;
        if (!empty($data['location']) && !$bin) {
            throw new \RuntimeException('That location is not in this warehouse.');
        }
        if ($bin && ($stop = Locations::stop($bin, 'putaway'))) {
            throw new \RuntimeException($stop);
        }
        $labour = $data['labour_cost'] ?? null;
        $build ??= new KitBuild(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'status' => 'draft']);
        $build->fill(['kind' => ($data['kind'] ?? 'build') === 'break' ? 'break' : 'build', 'kit_product_uuid' => $kit->uuid, 'warehouse_uuid' => $site->uuid, 'bin_location_uuid' => $bin?->uuid, 'inventory_uuid' => $row?->uuid, 'quantity' => (int) $data['quantity'], 'labour_cost' => is_numeric($labour) ? max(0, (float) $labour) : null, 'currency' => $kit->currency, 'reason' => $data['reason'] ?? null, 'note' => $data['note'] ?? null, 'lines' => $data['lines'] ?? null])->save();

        return $build;
    }

    /** Post it: the stock moves, the ledger names it, and what it cost is kept. */
    public static function post(KitBuild $build): KitBuild
    {
        return DB::transaction(function () use ($build) {
            $build = KitBuild::whereKey($build->getKey())->lockForUpdate()->firstOrFail();
            if ($build->status === 'built') {
                throw new \RuntimeException("{$build->number} was already posted.");
            }
            $kit    = Product::where('uuid', $build->kit_product_uuid)->firstOrFail();
            $with   = ['meta' => ['kit_build' => $build->number, 'reference_number' => $build->number]];
            $before = (int) Inventory::where('product_uuid', $kit->uuid)->where('warehouse_uuid', $build->warehouse_uuid)->sum('quantity');
            $build->kind === 'break' ? self::break($build, $kit, $with) : self::build($build, $kit, $with);
            $after = (int) Inventory::where('product_uuid', $kit->uuid)->where('warehouse_uuid', $build->warehouse_uuid)->sum('quantity');
            $build->fill(['status' => 'built', 'built_at' => now(), 'built_by_uuid' => session('user'), 'meta' => array_merge((array) $build->meta, ['on_hand' => [$before, $after]])])->save();
            Audit::create(['company_uuid' => $build->company_uuid, 'created_by_uuid' => session('user'), 'performed_by_uuid' => session('user'), 'auditable_uuid' => $build->uuid, 'auditable_type' => KitBuild::class, 'event_type' => AuditEventType::KIT_BUILD, 'action' => $build->kind === 'break' ? 'Kits Broken' : 'Kits Built', 'type' => $build->kind, 'reason' => $build->reason, 'old_values' => ['on_hand' => $before], 'new_values' => ['on_hand' => $after], 'meta' => ['number' => $build->number, 'product_uuid' => $kit->uuid, 'quantity' => $build->quantity], 'completed_at' => now()]);

            return $build;
        });
    }

    private static function build(KitBuild $build, Product $kit, array $with): void
    {
        $plan = self::plan($kit, $build->quantity, $build->warehouse_uuid);
        $cost = $plan['parts_cost'] !== null ? round($plan['parts_cost'] + (float) $build->labour_cost, 2) : null;
        if ($build->bin_location_uuid) {
            $with['location'] = $build->bin_location_uuid;
        }
        if ($cost !== null && $cost > 0) {
            $with['unit_cost'] = $cost;
        }
        Kits::assemble($kit, $build->quantity, $build->warehouse_uuid, data_get($build->meta, 'variant'), $with);
        $build->fill(['unit_cost' => $cost, 'lines' => $plan['lines']]);
    }

    private static function break(KitBuild $build, Product $kit, array $with): void
    {
        $asked = collect((array) $build->lines)->keyBy('product_uuid');
        $parts = ProductKitComponent::with('componentProduct')->where('kit_product_uuid', $kit->uuid)->get();
        foreach ($asked as $id => $line) {
            $bin = !empty($line['put_to']) ? BinLocation::where('warehouse_uuid', $build->warehouse_uuid)->where('uuid', $line['put_to'])->first() : null;
            if ($bin && ($stop = Locations::stop($bin, 'putaway'))) {
                throw new \RuntimeException($stop);
            }
            if (array_key_exists('put_to', $line)) {
                $with['put_to'][$id] = $bin?->uuid;
            }
        }
        Kits::disassemble($kit, $build->quantity, $build->warehouse_uuid, data_get($build->meta, 'variant'), $with + ['row' => $build->inventory_uuid]);
        $lines = $parts->map(function ($part) use ($asked, $build) {
            $line    = $asked[$part->component_product_uuid] ?? [];
            $returns = $part->quantity * $build->quantity;
            $damaged = min($returns, max(0, (int) ($line['damaged'] ?? 0)));
            $one     = null;
            if ($damaged) {
                // what came back broken is written off on the spot, as its own adjustment
                $row = StockTransaction::where('company_uuid', $build->company_uuid)->where('product_uuid', $part->component_product_uuid)->where('transaction_type', 'kit_returned')->where('meta->kit_build', $build->number)->orderByDesc('id')->value('inventory_uuid');
                $one = StockAdjustments::make(['inventory_uuid' => $row, 'product_uuid' => $part->component_product_uuid, 'warehouse_uuid' => $build->warehouse_uuid, 'reason' => 'Damaged', 'reason_code' => 'Damaged', 'note' => "Came out of {$build->number} damaged", 'reference' => $build->number, 'kit_build' => $build->number], 'damage', $damaged, $part->componentProduct);
            }

            return ['product_uuid' => $part->component_product_uuid, 'product_id' => $part->componentProduct?->public_id, 'name' => $part->componentProduct?->name, 'sku' => $part->componentProduct?->sku, 'per_kit' => (int) $part->quantity, 'returns' => $returns, 'damaged' => $damaged, 'adjustment' => $one?->number, 'put_to' => $line['put_to'] ?? null];
        });
        $build->fill(['lines' => $lines->values()->all()]);
    }

    /** Build or break at once, as the product's own page does, leaving the same record behind. */
    public static function quick(string $kind, Product $kit, int $quantity, string $warehouse, ?string $variant = null): int
    {
        return DB::transaction(function () use ($kind, $kit, $quantity, $warehouse, $variant) {
            $build       = new KitBuild(['company_uuid' => $kit->company_uuid, 'created_by_uuid' => session('user'), 'status' => 'draft', 'kind' => $kind, 'kit_product_uuid' => $kit->uuid, 'warehouse_uuid' => $warehouse, 'quantity' => max(0, $quantity), 'currency' => $kit->currency]);
            $build->meta = $variant ? ['variant' => $variant] : [];
            $build->save();

            return self::post($build)->quantity;
        });
    }
}
