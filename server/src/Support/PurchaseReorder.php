<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\ProductSupplier;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Purchase orders for what runs low: what to order from whom, and the drafts made from it. */
class PurchaseReorder
{
    /** Every product at or under its reorder point, with how many to order and from whom. */
    public static function lines(?string $warehouse = null): array
    {
        $low      = collect(StockOnHand::low($warehouse));
        $ids      = $low->pluck('product_uuid')->unique()->values();
        $products = Product::without(['category', 'supplier', 'variants', 'files'])->whereIn('uuid', $ids)->get()->keyBy('uuid');
        $sets     = DB::table('pallet_product_warehouse_settings')->whereIn('product_uuid', $ids)->whereNull('deleted_at')->get()->keyBy(fn ($row) => "{$row->product_uuid}:{$row->warehouse_uuid}");
        $offers   = ProductSupplier::with('supplier')->whereIn('product_uuid', $ids)->orderByDesc('is_preferred')->orderBy('id')->get()->groupBy('product_uuid');
        $owners   = Supplier::whereIn('uuid', $products->pluck('supplier_uuid')->filter()->unique())->get()->keyBy('uuid');

        return $low->map(function ($row) use ($products, $offers, $owners, $sets) {
            $product = $products[$row['product_uuid']];
            $offer   = ($offers[$row['product_uuid']] ?? collect())->first(fn ($one) => $one->is_preferred) ?? ($offers[$row['product_uuid']] ?? collect())->firstWhere('supplier_uuid', $product->supplier_uuid);
            $from    = $offer?->supplier ?? $owners[$product->supplier_uuid] ?? null;
            $amount  = (int) ($sets[$row['uuid']]->reorder_quantity ?? $product->reorder_quantity ?? 0);

            return [
                'key'       => $row['uuid'], 'product' => PurchaseDocument::product($product), 'warehouse' => $row['warehouse_uuid'] ? ['uuid' => $row['warehouse_uuid'], 'name' => $row['warehouse']] : null,
                'available' => $row['available'], 'reorder_point' => $row['reorder_point'], 'incoming' => $row['incoming'], 'suggested' => self::suggest($row['reorder_point'], $row['available'], $row['incoming'], $amount, $offer?->min_order_quantity),
                'is_kit'    => (bool) $product->is_kit, 'is_covered' => $row['available'] + $row['incoming'] > $row['reorder_point'], 'supplier' => $from ? self::supplier($from, $offer, $product) : null, 'cost' => (float) ($offer?->unit_cost ?: $product->unit_cost) ?: null, 'currency' => $offer?->currency ?: $product->currency,
                'others'    => ($offers[$row['product_uuid']] ?? collect())->filter(fn ($one) => $one->supplier)->map(fn ($one) => self::supplier($one->supplier, $one, $product) + ['cost' => (float) $one->unit_cost ?: null, 'currency' => $one->currency])->values()->all(),
            ];
        })->values()->all();
    }

    /** The reorder quantity, raised to cover the reorder point and to the supplier's minimum. */
    public static function suggest(int $point, int $available, int $incoming, int $amount, ?int $minimum): int
    {
        $need = max($amount, $point - $available - $incoming + 1);

        return $need > 0 ? max($need, (int) $minimum) : 0;
    }

    private static function supplier(Supplier $supplier, ?ProductSupplier $offer, Product $product): array
    {
        return ['uuid' => $supplier->uuid, 'id' => $supplier->public_id, 'name' => $supplier->name, 'is_preferred' => (bool) ($offer?->is_preferred ?? $product->supplier_uuid === $supplier->uuid), 'is_on_hold' => Purchasing::isOnHold($supplier), 'minimum' => $offer?->min_order_quantity, 'lead_days' => $offer?->lead_time_days ?? data_get($supplier->meta, 'terms.lead_time_days'), 'supplier_sku' => $offer?->supplier_sku];
    }

    /** One order per supplier and warehouse, filled with the supplier's terms. @return array<int, array<string, mixed>> */
    public static function plan(array $picked): array
    {
        $suppliers = Supplier::where('company_uuid', session('company'))->whereIn('uuid', array_filter(array_column($picked, 'supplier_uuid')))->get()->keyBy('uuid');
        $products  = Product::without(['category', 'supplier', 'variants', 'files', 'photo'])->where('company_uuid', session('company'))->whereIn('uuid', array_filter(array_column($picked, 'product_uuid')))->get()->keyBy('uuid');
        $offers    = ProductSupplier::whereIn('product_uuid', $products->keys())->get()->keyBy(fn ($row) => "{$row->product_uuid}:{$row->supplier_uuid}");

        return collect($picked)->filter(fn ($line) => isset($suppliers[$line['supplier_uuid'] ?? ''], $products[$line['product_uuid'] ?? '']) && !$products[$line['product_uuid']]->is_kit && (int) ($line['quantity'] ?? 0) > 0)
            ->groupBy(fn ($line) => "{$line['supplier_uuid']}:" . ($line['warehouse_uuid'] ?? ''))->map(function (Collection $group, $key) use ($suppliers, $products, $offers) {
                [$supplier, $place] = explode(':', $key);
                $supplier           = $suppliers[$supplier];
                $terms              = (array) data_get($supplier->meta, 'terms', []);
                $tax                = self::tax($terms);
                $lead               = 0;
                $lines              = $group->map(function ($line) use ($products, $offers, $supplier, $tax, &$lead) {
                    $product = $products[$line['product_uuid']];
                    $offer   = $offers["{$product->uuid}:{$supplier->uuid}"] ?? null;
                    $lead    = max($lead, (int) ($offer?->lead_time_days ?? 0));

                    return ['product_uuid' => $product->uuid, 'name' => $product->name, 'sku' => $product->sku, 'supplier_sku' => $offer?->supplier_sku, 'quantity' => (int) $line['quantity'], 'unit_cost' => (float) ($offer?->unit_cost ?: $product->unit_cost) ?: null, 'discount' => 0, 'category_uuid' => $product->category_uuid] + $tax;
                })->values()->all();
                $lead     = $lead ?: (int) data_get($terms, 'lead_time_days', 0);
                $currency = data_get($terms, 'currency') ?: $group->map(fn ($line) => $offers["{$line['product_uuid']}:{$supplier->uuid}"]->currency ?? null)->filter()->first() ?: PalletSettings::currency();
                // a product's own cost only counts when it is in the currency of the order
                foreach ($lines as $at => $line) {
                    $product = $products[$line['product_uuid']];
                    if (!($offers["{$product->uuid}:{$supplier->uuid}"] ?? null)?->unit_cost && $product->currency && $product->currency !== $currency) {
                        $lines[$at]['unit_cost'] = null;
                    }
                }
                $totals   = Purchasing::totals($lines);
                $match    = PurchaseApprovals::match(['total' => $totals['total'], 'currency' => $currency, 'warehouse_uuid' => $place ?: null, 'supplier_uuid' => $supplier->uuid, 'categories' => array_filter(array_column($lines, 'category_uuid')), 'is_first' => PurchaseApprovals::isFirst($supplier->uuid)]);

                return [
                    'key'      => $key, 'supplier_uuid' => $supplier->uuid, 'supplier' => $supplier->name, 'warehouse_uuid' => $place ?: null, 'warehouse' => $place ? DB::table('pallet_warehouses')->where('uuid', $place)->value('name') : null, 'is_on_hold' => Purchasing::isOnHold($supplier),
                    'currency' => $currency, 'expected_at' => now()->addDays($lead)->format('Y-m-d'), 'lead_days' => $lead, 'payment_terms' => data_get($terms, 'payment_terms'), 'incoterms' => data_get($terms, 'incoterms'), 'ship_via' => data_get($terms, 'ship_via'), 'contact' => PurchaseDocument::contacts($supplier)[0] ?? null,
                    'lines'    => $lines, 'totals' => $totals, 'steps' => PurchaseApprovals::withPeople($match['steps']),
                ];
            })->values()->all();
    }

    /** The tax a supplier charges: its own, else none. @return array{tax_name: ?string, tax_rate: float} */
    public static function tax(array $terms): array
    {
        $name = data_get($terms, 'tax');
        $set  = collect((array) PalletSettings::get('purchasing.taxes', []))->firstWhere('name', $name);
        $rate = $set['rate'] ?? (preg_match('/(\d+(?:\.\d+)?)\s*%/', (string) $name, $found) ? (float) $found[1] : 0);

        return $name && $rate > 0 ? ['tax_name' => $name, 'tax_rate' => (float) $rate] : ['tax_name' => null, 'tax_rate' => 0.0];
    }

    /**
     * All the drafts or none.
     *
     * @return Collection<int, PurchaseOrder>
     */
    public static function create(array $picked, bool $submit = false): Collection
    {
        return DB::transaction(function () use ($picked, $submit) {
            $plans = self::plan($picked);
            if (!$plans) {
                throw new \RuntimeException('Nothing to order: pick a line with a supplier and a quantity.');
            }

            return collect($plans)->map(function ($plan) use ($submit) {
                if (!$plan['warehouse_uuid']) {
                    throw new \RuntimeException("Say which warehouse the order for {$plan['supplier']} ships to.");
                }
                $order = Purchasing::save(null, ['source' => 'low_stock'] + $plan);

                return $submit ? PurchaseApprovals::submit($order) : $order;
            });
        });
    }
}
