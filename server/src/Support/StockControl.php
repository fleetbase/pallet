<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\User;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** What transfers, counts, lots and reservations share: reading a stock row, people, the trail. */
class StockControl
{
    /** Statuses a row can have and still be used. Everything else is held back. */
    public const USABLE = ['active', 'available'];
    public const HELD   = 'quarantined';

    /** @var array<string, ?string> */
    protected static array $names = [];

    public static function product(Product $product): array
    {
        return ['uuid' => $product->uuid, 'public_id' => $product->public_id, 'name' => $product->name, 'sku' => $product->sku, 'photo' => $product->photo_url, 'barcode' => $product->barcode, 'lot_tracked' => (bool) $product->is_lot_tracked, 'currency' => $product->currency];
    }

    public static function lot(?Inventory $row): ?string
    {
        return $row?->lot_number ?: $row?->batch?->batch_number;
    }

    /** What one unit on a row cost, in minor units, or null when nobody said. */
    public static function cost(?Inventory $row, ?Product $product = null): ?float
    {
        $cost = $row?->unit_cost ?? ($product ?? $row?->product)?->unit_cost;

        return $cost !== null && (float) $cost > 0 ? (float) $cost : null;
    }

    public static function person(?string $uuid): ?array
    {
        if (!$uuid) {
            return null;
        }
        static::$names[$uuid] ??= User::withTrashed()->where('uuid', $uuid)->value('name');

        return static::$names[$uuid] ? ['uuid' => $uuid, 'name' => static::$names[$uuid]] : null;
    }

    /** People who can be given warehouse work: staff, not drivers, contacts or customers. */
    public static function staff(): Collection
    {
        return User::whereHas('companyUsers', fn ($query) => $query->where('company_uuid', session('company'))->where('status', 'active'))
            ->whereIn('type', ['admin', 'user'])->orderBy('name')->get(['uuid', 'public_id', 'name', 'email', 'type']);
    }

    /** What was written about a record, newest first. */
    public static function trail(string $uuid, string $type, int $limit = 40): array
    {
        return Audit::forSubject($uuid, $type)->orderByDesc('id')->limit($limit)->get()
            ->map(fn ($audit) => ['id' => $audit->public_id, 'action' => $audit->action, 'type' => $audit->type, 'reason' => $audit->reason, 'meta' => $audit->meta, 'by' => self::person($audit->performed_by_uuid)['name'] ?? null, 'at' => $audit->created_at?->toIso8601String()])->all();
    }

    public static function at($value): ?string
    {
        return $value ? Carbon::parse($value)->toIso8601String() : null;
    }

    public static function bin(?BinLocation $bin): ?array
    {
        return $bin ? ['uuid' => $bin->uuid, 'id' => $bin->public_id, 'name' => $bin->bin_number, 'zone' => $bin->zone?->code ?: $bin->zone?->name] : null;
    }

    /** The row units of one kind go on in a location, made empty when there is none. Locked. */
    public static function place(array $same, array $carry = []): Inventory
    {
        $same += ['company_uuid' => session('company'), 'variant_uuid' => null, 'batch_uuid' => null, 'lot_number' => null, 'bin_location_uuid' => null, 'serial_number' => null, 'status' => 'active'];
        $row = Inventory::where($same)->orderBy('id')->lockForUpdate()->first();
        if ($row) {
            return $row;
        }
        $zone = $same['bin_location_uuid'] ? BinLocation::where('uuid', $same['bin_location_uuid'])->value('zone_uuid') : null;

        return Inventory::create($same + ['zone_uuid' => $zone, 'created_by_uuid' => session('user'), 'quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0] + $carry);
    }

    /** Change what is on hand and write the movement with it. Refuses to go under what is reserved. */
    public static function change(Inventory $row, int $units, string $type, array $meta = []): void
    {
        $after = (int) $row->quantity + $units;
        if ($after < (int) $row->reserved_quantity) {
            $name = $row->product?->name ?? 'This stock';
            throw new \RuntimeException($row->reserved_quantity > 0 ? "{$name} has {$row->reserved_quantity} reserved there, so on hand cannot go to {$after}." : "{$name} has only {$row->quantity} there.");
        }
        $row->quantity = $after;
        $row->syncAvailableQuantity();
        $row->save();
        $row->recordStockTransaction($type, $units, $meta);
    }

    /** A page of rows the way the lists read it. */
    public static function page(Request $request, $query, callable $row): JsonResponse
    {
        $page = $query->paginate(min(200, max(1, (int) $request->input('limit', 50))));

        return response()->json(['data' => collect($page->items())->map($row)->values(), 'meta' => ['total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage()]]);
    }

    /** Sort by one of the named columns; `-name` is newest or largest first. */
    public static function sort($query, ?string $sort, array $columns, string $default): void
    {
        $sort = in_array(ltrim((string) $sort, '-'), array_keys($columns)) ? $sort : $default;
        $query->orderBy($columns[ltrim($sort, '-')], str_starts_with($sort, '-') ? 'desc' : 'asc');
    }

    /** Like, with what people type taken literally. */
    public static function like(string $text): string
    {
        return '%' . addcslashes(trim($text), '%_\\') . '%';
    }

    /** Run a change and answer with its refusal in words when there is one. */
    public static function attempt(callable $change): JsonResponse
    {
        try {
            $result = $change();

            return $result instanceof JsonResponse ? $result : response()->json($result);
        } catch (QueryException $broken) {
            throw $broken;
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }
}
