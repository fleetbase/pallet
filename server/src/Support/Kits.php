<?php

namespace Fleetbase\Pallet\Support;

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
        $rows = ProductKitComponent::with('componentProduct')->where('kit_product_uuid', $kit->uuid)->orderBy('sort_order')->get()->filter(fn ($row) => $row->componentProduct)
            ->map(function ($row) use ($warehouse) {
                $free = (int) static::stock($row->component_product_uuid, $warehouse)->sum('available_quantity');

                return ['id' => $row->public_id, 'product_id' => $row->componentProduct->public_id, 'product_uuid' => $row->component_product_uuid, 'name' => $row->componentProduct->name, 'sku' => $row->componentProduct->sku, 'unit_cost' => $row->componentProduct->unit_cost !== null ? (float) $row->componentProduct->unit_cost : null, 'quantity' => (int) $row->quantity, 'available' => $free, 'builds' => intdiv(max(0, $free), max(1, (int) $row->quantity))];
            })->values();

        $least = $rows->sortBy('builds')->first();

        return ['components' => $rows->all(), 'buildable' => (int) ($least['builds'] ?? 0), 'limited_by' => $least['name'] ?? null, 'prebuilt' => (int) static::stock($kit->uuid, $warehouse)->sum('available_quantity')];
    }

    /** Take the components and put kits on the shelf. */
    public static function assemble(Product $kit, int $quantity, string $warehouse): int
    {
        return DB::transaction(function () use ($kit, $quantity, $warehouse) {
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
                static::take($part->component_product_uuid, $warehouse, $need, 'kit_consumed', ['reason' => "Built into {$kit->name}", 'kit_uuid' => $kit->uuid]);
            }
            static::put($kit, $warehouse, $quantity, 'kit_assembled', ['reason' => 'Built from components']);

            return $quantity;
        });
    }

    /** Take kits off the shelf and put their components back. */
    public static function disassemble(Product $kit, int $quantity, string $warehouse): int
    {
        return DB::transaction(function () use ($kit, $quantity, $warehouse) {
            $parts = ProductKitComponent::with('componentProduct')->where('kit_product_uuid', $kit->uuid)->get();
            $free  = (int) static::stock($kit->uuid, $warehouse)->sum('available_quantity');
            if ($quantity < 1 || $parts->isEmpty()) {
                throw new \RuntimeException($parts->isEmpty() ? 'This kit has no components.' : 'Enter how many kits to take apart.');
            }
            if ($free < $quantity) {
                throw new \RuntimeException("Only {$free} kits are available here.");
            }
            static::take($kit->uuid, $warehouse, $quantity, 'kit_disassembled', ['reason' => 'Taken apart']);
            foreach ($parts as $part) {
                static::put($part->componentProduct, $warehouse, $part->quantity * $quantity, 'kit_returned', ['reason' => "Taken out of {$kit->name}", 'kit_uuid' => $kit->uuid]);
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

    protected static function take(string $product, string $warehouse, int $quantity, string $type, array $meta): void
    {
        foreach (static::stock($product, $warehouse)->where('available_quantity', '>', 0)->orderByRaw('CASE WHEN expiry_date_at IS NULL THEN 1 ELSE 0 END, expiry_date_at, created_at')->lockForUpdate()->get() as $row) {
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

    protected static function put(Product $product, string $warehouse, int $quantity, string $type, array $meta): void
    {
        $row = static::stock($product->uuid, $warehouse)->whereNull('batch_uuid')->whereNull('lot_number')->whereNull('serial_number')->whereNull('variant_uuid')->orderByDesc('created_at')->lockForUpdate()->first()
            ?? Inventory::create(['company_uuid' => session('company'), 'created_by_uuid' => session('user'), 'product_uuid' => $product->uuid, 'warehouse_uuid' => $warehouse, 'quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0, 'status' => 'active', 'unit_cost' => $product->unit_cost, 'received_at' => now()]);
        $row->add($quantity, $type, $meta);
    }
}
