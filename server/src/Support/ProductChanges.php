<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\Category;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\Supplier;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One change applied to many products. Every product answers for itself: changed, skipped
 * (the change does not apply to it) or failed (it was refused), with the reason. The same
 * code previews and applies, so what is confirmed is what happens.
 */
class ProductChanges
{
    public const PRICE_FIELDS = ['unit_price', 'sale_price', 'unit_cost'];
    public const TRACKING     = ['is_lot_tracked', 'is_serialized', 'is_perishable', 'requires_quality_check'];

    /**
     * @param Collection<int, Product> $products
     *
     * @return array{rows: array<int, array<string, mixed>>, summary: array<string, int>, change_set: ?array}
     */
    public static function run(Collection $products, array $changes, bool $dryRun, ?string $label = null): array
    {
        $changes = static::resolve($changes);
        $rows    = $products->map(fn (Product $product) => static::row($product, $changes))->values();

        if (!$dryRun) {
            $rows = $rows->map(function (array $row) use ($products) {
                if ($row['outcome'] !== 'changed') {
                    return $row;
                }
                try {
                    DB::transaction(fn () => $products->firstWhere('uuid', $row['uuid'])->forceFill($row['after'])->save());
                } catch (\Throwable $e) {
                    return array_merge($row, ['outcome' => 'failed', 'reason' => $e->getMessage()]);
                }

                return $row;
            });
        }

        return static::result($rows, $dryRun, 'bulk', $label);
    }

    /** Archive or delete many; each is refused on its own for what it still holds. */
    public static function end(Collection $products, string $action, bool $dryRun): array
    {
        $rows = $products->map(function (Product $product) use ($action, $dryRun) {
            $reason = $action === 'archive' ? static::archiveBlocker($product) : static::deleteBlocker($product);
            $row    = static::base($product) + ['before' => ['status' => $product->status], 'after' => ['status' => $action === 'archive' ? 'archived' : 'deleted'], 'deleted' => $action === 'delete'];
            if ($reason) {
                return $row + ['outcome' => 'failed', 'reason' => $reason];
            }
            if ($action === 'archive' && $product->status === 'archived') {
                return $row + ['outcome' => 'skipped', 'reason' => 'Already archived.'];
            }
            if (!$dryRun) {
                try {
                    $action === 'archive' ? static::archive($product) : DB::transaction(fn () => $product->delete());
                } catch (\Throwable $e) {
                    return $row + ['outcome' => 'failed', 'reason' => $e->getMessage()];
                }
            }

            return $row + ['outcome' => 'changed', 'reason' => null];
        })->values();

        return static::result($rows, $dryRun, $action, null);
    }

    /** Holds whose order will never ship them: it ended, or it was deleted. */
    public static function staleHolds(string $productUuid): Collection
    {
        return InventoryReservation::with('salesOrder')->where('product_uuid', $productUuid)->where('status', 'active')->get()
            ->filter(fn ($hold) => $hold->is_expired || ($hold->sales_order_uuid && (!$hold->salesOrder || in_array($hold->salesOrder->status, \Fleetbase\Pallet\Models\SalesOrder::ENDED))))
            ->values();
    }

    public static function archiveBlocker(Product $product): ?string
    {
        $open = array_filter($product->openOrders());
        if ($open) {
            return 'On ' . collect($open)->map(fn ($count, $kind) => static::orders($count, $kind))->implode(' and ') . '. Close or cancel ' . (array_sum($open) === 1 ? 'it' : 'them') . ' first.';
        }
        $live = InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->count() - static::staleHolds($product->uuid)->count();

        return $live > 0 ? "{$live} active " . ($live === 1 ? 'reservation holds' : 'reservations hold') . ' its stock. Release ' . ($live === 1 ? 'it' : 'them') . ' first.' : null;
    }

    /** Archive hides the product from lists and pickers; stock and history stay. */
    public static function archive(Product $product): int
    {
        return DB::transaction(function () use ($product) {
            $released = static::staleHolds($product->uuid)->filter(fn ($hold) => $hold->release())->count();
            $product->forceFill(['status' => 'archived', 'meta' => array_merge((array) $product->meta, ['archived_at' => now()->toIso8601String(), 'archived_by' => \Fleetbase\Models\User::where('uuid', session('user'))->value('name'), 'status_before_archive' => $product->status])])->save();

            return $released;
        });
    }

    /**
     * Everything that stops a delete, each with what to do about it.
     *
     * @return array<int, array{kind: string, count: int, message: string}>
     */
    public static function blockers(Product $product): array
    {
        $units    = (int) $product->inventories()->sum('quantity');
        $batches  = (int) $product->batches()->sum('quantity');
        $holds    = InventoryReservation::where('product_uuid', $product->uuid)->where('status', 'active')->count();
        $in       = DB::table('pallet_product_kit_components as k')->join('pallet_products as p', 'p.uuid', '=', 'k.kit_product_uuid')->where('k.component_product_uuid', $product->uuid)->whereNull('k.deleted_at')->whereNull('p.deleted_at')->pluck('p.public_id');
        $kits     = $in->count();
        $blockers = [];
        if ($units > 0) {
            $blockers[] = ['kind' => 'stock', 'count' => $units, 'message' => "It still holds {$units} units of stock."];
        } elseif ($batches > 0) {
            $blockers[] = ['kind' => 'lots', 'count' => $batches, 'message' => "Its lots still count {$batches} units."];
        }
        if ($holds > 0) {
            $blockers[] = ['kind' => 'reservations', 'count' => $holds, 'message' => $holds === 1 ? '1 active reservation.' : "{$holds} active reservations."];
        }
        foreach (array_filter($product->openOrders()) as $kind => $count) {
            $blockers[] = ['kind' => $kind, 'count' => $count, 'message' => 'On ' . static::orders($count, $kind) . '.'];
        }
        if ($kits > 0) {
            $blockers[] = ['kind' => 'kits', 'id' => $in->first(), 'count' => $kits, 'message' => 'A component of ' . ($kits === 1 ? '1 kit.' : "{$kits} kits.")];
        }

        return $blockers;
    }

    public static function deleteBlocker(Product $product): ?string
    {
        return collect(static::blockers($product))->pluck('message')->implode(' ') ?: null;
    }

    /** The change each product would get, and why not when it gets none. */
    protected static function row(Product $product, array $changes): array
    {
        $after = Arr::only($changes, ['status', 'category_uuid', 'supplier_uuid', 'reorder_point', 'reorder_quantity']);
        $notes = [];

        if ($tags = data_get($changes, 'tags')) {
            $after['tags'] = array_values(array_unique(array_merge(array_diff((array) $product->tags, (array) data_get($tags, 'remove', [])), (array) data_get($tags, 'add', []))));
        }

        $price = data_get($changes, 'price');
        if ($price) {
            $field = $price['field'];
            $old   = $product->{$field};
            if ($price['mode'] !== 'set' && ($old === null || (float) $old <= 0)) {
                $notes[] = 'It has no ' . str_replace('_', ' ', $field) . ' to change.';
            } else {
                $after[$field] = static::price((float) $old, $price);
                if ($after[$field] < 0) {
                    unset($after[$field]);
                    $notes[] = 'The new price would be below zero.';
                } elseif ($field === 'unit_price' && data_get($price, 'keep_sale_below') && (float) $product->sale_price > 0 && (float) $product->sale_price >= $after[$field]) {
                    // the sale price keeps the share of the price it had, so it stays a sale
                    $share               = (float) $old > 0 ? min(0.99, (float) $product->sale_price / (float) $old) : 0.99;
                    $after['sale_price'] = round($after[$field] * $share);
                }
            }
        }

        foreach (Arr::only((array) data_get($changes, 'tracking', []), self::TRACKING) as $flag => $value) {
            if ((bool) $product->{$flag} !== (bool) $value && (int) $product->inventories()->sum('quantity') > 0) {
                $notes[] = 'Tracking changes one product at a time while it holds stock.';
                continue;
            }
            $after[$flag] = (bool) $value;
        }

        $before = [];
        foreach ($after as $key => $value) {
            $current = $product->{$key};
            if (json_encode(ChangeSet::plain($current)) === json_encode(ChangeSet::plain(is_bool($value) ? (int) $value : $value)) || (is_bool($value) && (bool) $current === $value)) {
                unset($after[$key]);
            } else {
                $before[$key] = $current;
            }
        }

        $row = static::base($product) + ['before' => $before, 'after' => $after];
        if (!$after) {
            return $row + ['outcome' => 'skipped', 'reason' => $notes ? implode(' ', $notes) : 'Already has this value.'];
        }

        $cost  = (float) ($after['unit_cost'] ?? $product->unit_cost);
        $sells = (float) ($after['unit_price'] ?? $product->unit_price);

        return $row + ['outcome' => 'changed', 'reason' => null, 'margin' => $cost > 0 && $sells > 0 ? round(($sells - $cost) / $sells * 100) : null];
    }

    /** Set, raise or lower a price in minor units by percent or amount, then round. */
    protected static function price(float $old, array $change): float
    {
        $value = (float) $change['value'];
        $step  = data_get($change, 'unit') === 'percent' ? $old * $value / 100 : $value;
        $new   = match ($change['mode']) {
            'increase' => $old + $step,
            'decrease' => $old - $step,
            default    => $value,
        };
        $round = (float) data_get($change, 'round', 1);

        return $round > 0 ? round($new / $round) * $round : round($new);
    }

    /** Turn ids into records of this company, refusing what is not there. */
    protected static function resolve(array $changes): array
    {
        $company = session('company');
        if (!empty($changes['category_uuid'])) {
            $changes['category_uuid'] = Category::where(fn ($query) => $query->where('uuid', $changes['category_uuid'])->orWhere('public_id', $changes['category_uuid']))->where(fn ($query) => $query->where('company_uuid', $company)->orWhere('owner_uuid', $company))->valueOrFail('uuid');
        }
        if (!empty($changes['supplier_uuid'])) {
            $changes['supplier_uuid'] = Supplier::where('company_uuid', $company)->where(fn ($query) => $query->where('uuid', $changes['supplier_uuid'])->orWhere('public_id', $changes['supplier_uuid']))->valueOrFail('uuid');
        }
        if ($price = data_get($changes, 'price')) {
            if (!in_array(data_get($price, 'field'), self::PRICE_FIELDS) || !in_array(data_get($price, 'mode'), ['set', 'increase', 'decrease']) || !is_numeric(data_get($price, 'value'))) {
                throw new \RuntimeException('Choose a price, how it changes and by how much.');
            }
        }

        return $changes;
    }

    protected static function base(Product $product): array
    {
        return ['uuid' => $product->uuid, 'id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'currency' => $product->currency, 'prices' => $product->only(self::PRICE_FIELDS)];
    }

    protected static function orders(int $count, string $kind): string
    {
        $noun = ['sales' => 'open sales order', 'purchases' => 'open purchase order', 'transfers' => 'open transfer'][$kind];

        return "{$count} {$noun}" . ($count === 1 ? '' : 's');
    }

    protected static function result(Collection $rows, bool $dryRun, string $type, ?string $label): array
    {
        $summary = ['changed' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $summary[$row['outcome']]++;
        }
        $set = null;
        if (!$dryRun && $summary['changed'] > 0) {
            $set = ChangeSet::create([
                'company_uuid'    => session('company'),
                'created_by_uuid' => session('user'),
                'type'            => $type,
                'label'           => $label,
                'status'          => 'applied',
                'summary'         => $summary,
                'rows'            => $rows->all(),
                'undo_until'      => now()->addHours(ChangeSet::UNDO_HOURS),
            ]);
        }

        return ['rows' => $rows->all(), 'summary' => $summary, 'change_set' => $set ? ['id' => $set->uuid, 'undo_until' => $set->undo_until?->toIso8601String()] : null];
    }
}
