<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductKitComponent;
use Illuminate\Support\Facades\DB;

/**
 * Kits: how many can be built from what is on the shelf, and the stock that moves when
 * they are put together or taken apart. Both sides are written in one transaction, so a
 * kit never appears without its components leaving.
 */
class Kits
{
    /** @return array{components: array<int, array<string, mixed>>, buildable: int, limited_by: ?string, prebuilt: int} */
    public static function buildable(Product $kit, ?string $warehouse = null): array
    {
        $lines    = ProductKitComponent::with('componentProduct')->where('kit_product_uuid', $kit->uuid)->orderBy('sort_order')->get()->filter(fn ($row) => $row->componentProduct);
        $incoming = DB::table('pallet_purchase_order_items as i')->join('pallet_purchase_orders as o', 'o.uuid', '=', 'i.purchase_order_uuid')->whereIn('i.product_uuid', $lines->pluck('component_product_uuid'))->whereNull('i.deleted_at')->whereNull('o.deleted_at')->whereIn('o.status', Warehouses::INCOMING_PURCHASE)->where('o.is_incoming', true)->whereColumn('i.quantity', '>', DB::raw('COALESCE(i.quantity_received, 0)'))
            ->orderBy('o.expected_delivery_at')->get(['i.product_uuid', 'o.public_id', 'o.order_number', DB::raw('i.quantity - COALESCE(i.quantity_received, 0) - COALESCE(i.closed_short, 0) as units')])->groupBy('product_uuid');
        $rows = $lines
            ->map(function ($row) use ($warehouse, $incoming) {
                $next = $incoming->get($row->component_product_uuid)?->first();
                $free = (int) static::stock($row->component_product_uuid, $warehouse)->sum('available_quantity');

                return ['id' => $row->public_id, 'product_id' => $row->componentProduct->public_id, 'product_uuid' => $row->component_product_uuid, 'name' => $row->componentProduct->name, 'sku' => $row->componentProduct->sku, 'unit_cost' => $row->componentProduct->unit_cost !== null ? (float) $row->componentProduct->unit_cost : null, 'quantity' => (int) $row->quantity, 'available' => $free, 'builds' => intdiv(max(0, $free), max(1, (int) $row->quantity)), 'unit_price' => $row->componentProduct->unit_price !== null ? (float) $row->componentProduct->unit_price : null, 'currency' => $row->componentProduct->currency, 'incoming' => $next ? ['order' => $next->order_number ?: $next->public_id, 'order_id' => $next->public_id, 'units' => (int) $next->units] : null];
            })->values();

        $least = $rows->sortBy('builds')->first();

        return ['components' => $rows->all(), 'buildable' => (int) ($least['builds'] ?? 0), 'limited_by' => $least['name'] ?? null, 'prebuilt' => (int) static::stock($kit->uuid, $warehouse)->sum('available_quantity')];
    }

    /**
     * Take the components and put kits on the shelf.
     *
     * @param array{meta?: array<string, mixed>, location?: ?string, unit_cost?: ?float} $with what the ledger should name, where the kits go and what one cost
     */
    public static function assemble(Product $kit, int $quantity, string $warehouse, ?string $variant = null, array $with = []): int
    {
        return DB::transaction(function () use ($kit, $quantity, $warehouse, $variant, $with) {
            $parts = ProductKitComponent::with('componentProduct')->where('kit_product_uuid', $kit->uuid)->get();
            if ($quantity < 1 || $parts->isEmpty()) {
                throw new \RuntimeException($parts->isEmpty() ? 'This kit has no components.' : 'Enter how many kits to build.');
            }
            foreach ($parts as $part) {
                $need = $part->quantity * $quantity;
                $free = (int) static::stock($part->component_product_uuid, $warehouse)->sum('available_quantity');
                if ($free < $need) {
                    throw new \RuntimeException("{$quantity} kits need {$need} of {$part->componentProduct->name}; {$free} are available here.");
                }
                static::take($part->component_product_uuid, $warehouse, $need, 'kit_consumed', ($with['meta'] ?? []) + ['reason' => "Built into {$kit->name}", 'kit_uuid' => $kit->uuid]);
            }
            static::put($kit, $warehouse, $quantity, 'kit_assembled', ($with['meta'] ?? []) + ['reason' => 'Built from components'], $variant, $with);

            return $quantity;
        });
    }

    /**
     * Take kits off the shelf and put their components back.
     *
     * @param array{meta?: array<string, mixed>, row?: ?string, put_to?: array<string, ?string>} $with what the ledger should name, the stock row the kits come from and where each component goes
     */
    public static function disassemble(Product $kit, int $quantity, string $warehouse, ?string $variant = null, array $with = []): int
    {
        return DB::transaction(function () use ($kit, $quantity, $warehouse, $variant, $with) {
            $parts = ProductKitComponent::with('componentProduct')->where('kit_product_uuid', $kit->uuid)->get();
            $free  = (int) static::stock($kit->uuid, $warehouse)->when($variant, fn ($query) => $query->where('variant_uuid', $variant))->when($with['row'] ?? null, fn ($query, $row) => $query->where('uuid', $row))->sum('available_quantity');
            if ($quantity < 1 || $parts->isEmpty()) {
                throw new \RuntimeException($parts->isEmpty() ? 'This kit has no components.' : 'Enter how many kits to take apart.');
            }
            if ($free < $quantity) {
                throw new \RuntimeException("Only {$free} kits are available here.");
            }
            static::take($kit->uuid, $warehouse, $quantity, 'kit_disassembled', ($with['meta'] ?? []) + ['reason' => 'Taken apart'], $variant, $with['row'] ?? null);
            foreach ($parts as $part) {
                $place = array_key_exists($part->component_product_uuid, $with['put_to'] ?? []) ? ['location' => $with['put_to'][$part->component_product_uuid]] : [];
                static::put($part->componentProduct, $warehouse, $part->quantity * $quantity, 'kit_returned', ($with['meta'] ?? []) + ['reason' => "Taken out of {$kit->name}", 'kit_uuid' => $kit->uuid], null, $place);
            }

            return $quantity;
        });
    }

    /** Why a product cannot become a kit yet. @return array<int, array{kind: string, message: string}> */
    public static function blockers(Product $product): array
    {
        $open  = $product->openOrders();
        $holds = InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->count();
        $list  = [];
        if ($holds) {
            $list[] = ['kind' => 'reservations', 'message' => $holds === 1 ? '1 active reservation holds its stock. Release it first.' : "{$holds} active reservations hold its stock. Release them first."];
        }
        if ($open['purchases']) {
            $list[] = ['kind' => 'purchases', 'message' => $open['purchases'] === 1 ? 'It is on 1 open purchase order.' : "It is on {$open['purchases']} open purchase orders."];
        }
        if ($product->has_variants) {
            $list[] = ['kind' => 'variants', 'message' => 'It has variants; a kit is one product.'];
        }

        return $list;
    }

    /**
     * Turn a product into a kit. Units it holds stay as kits already built, or are taken
     * apart into the components now.
     *
     * @param array<int, array{component: string, quantity: int}> $components
     */
    public static function convert(Product $product, array $components, string $stock): array
    {
        return DB::transaction(function () use ($product, $components, $stock) {
            if ($blockers = static::blockers($product)) {
                throw new \RuntimeException($blockers[0]['message']);
            }
            if (!$components) {
                throw new \RuntimeException('Add at least one component.');
            }
            foreach (array_values($components) as $index => $line) {
                $component = Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $line['component'])->orWhere('public_id', $line['component']))->firstOrFail();
                if (static::contains($component->uuid, $product->uuid)) {
                    throw new \RuntimeException($component->uuid === $product->uuid ? 'A kit cannot contain itself.' : "{$component->name} already contains {$product->name}.");
                }
                ProductKitComponent::updateOrCreate(['kit_product_uuid' => $product->uuid, 'component_product_uuid' => $component->uuid], ['company_uuid' => session('company'), 'quantity' => max(1, (int) $line['quantity']), 'sort_order' => $index]);
            }
            $product->forceFill(['is_kit' => true])->save();

            $apart = 0;
            if ($stock === 'disassemble') {
                foreach (Inventory::where('product_uuid', $product->uuid)->where('quantity', '>', 0)->selectRaw('warehouse_uuid, SUM(quantity) as units')->groupBy('warehouse_uuid')->toBase()->get() as $row) {
                    $apart += static::disassemble($product, (int) $row->units, $row->warehouse_uuid);
                }
            }

            return ['disassembled' => $apart] + static::buildable($product);
        });
    }

    /** Whether a product is, or has inside it at any depth, another. */
    public static function contains(string $outer, string $inner, int $depth = 0): bool
    {
        if ($outer === $inner) {
            return true;
        }

        return $depth < 10 && ProductKitComponent::where('kit_product_uuid', $outer)->pluck('component_product_uuid')->contains(fn ($uuid) => static::contains($uuid, $inner, $depth + 1));
    }

    protected static function stock(string $product, ?string $warehouse)
    {
        return Inventory::where('company_uuid', session('company'))->where('product_uuid', $product)->when($warehouse, fn ($query) => $query->where('warehouse_uuid', $warehouse))->where(fn ($query) => $query->whereNull('status')->orWhere('status', 'active'))->where(fn ($query) => $query->whereNull('expiry_date_at')->orWhere('expiry_date_at', '>', now()));
    }

    protected static function take(string $product, string $warehouse, int $quantity, string $type, array $meta, ?string $variant = null, ?string $only = null): void
    {
        foreach (static::stock($product, $warehouse)->when($only, fn ($query) => $query->where('uuid', $only))->when($variant, fn ($query) => $query->where('variant_uuid', $variant))->where('available_quantity', '>', 0)->orderByRaw('CASE WHEN expiry_date_at IS NULL THEN 1 ELSE 0 END, expiry_date_at, created_at')->lockForUpdate()->get() as $row) {
            $part = min($quantity, (int) $row->available_quantity);
            if ($part > 0) {
                $row->deduct($part, $type, $meta);
                $quantity -= $part;
            }
        }
        if ($quantity > 0) {
            throw new \RuntimeException('The stock changed while this was being posted. Try again.');
        }
    }

    protected static function put(Product $product, string $warehouse, int $quantity, string $type, array $meta, ?string $variant = null, array $with = []): void
    {
        if ($variant && !$product->variants()->where('uuid', $variant)->exists()) {
            throw new \RuntimeException('That variant no longer exists.');
        }
        $row = static::stock($product->uuid, $warehouse)->whereNull('batch_uuid')->whereNull('lot_number')->whereNull('serial_number')->where('variant_uuid', $variant)->when(array_key_exists('location', $with), fn ($query) => $query->where('bin_location_uuid', $with['location']))->orderByDesc('created_at')->lockForUpdate()->first()
            ?? Inventory::create(['bin_location_uuid' => $with['location'] ?? null, 'zone_uuid' => isset($with['location']) ? BinLocation::where('uuid', $with['location'])->value('zone_uuid') : null] + ['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'product_uuid' => $product->uuid, 'variant_uuid' => $variant, 'warehouse_uuid' => $warehouse, 'quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0, 'status' => 'active', 'unit_cost' => $product->unit_cost, 'received_at' => now()]);
        if (isset($with['unit_cost'])) {
            // the row's cost is the average of what was there and what was just built
            $held           = max(0, (int) $row->quantity);
            $row->unit_cost = $held && $row->unit_cost !== null ? round(($held * (float) $row->unit_cost + $quantity * $with['unit_cost']) / ($held + $quantity), 4) : $with['unit_cost'];
        }
        $row->add($quantity, $type, $meta);
    }
}
