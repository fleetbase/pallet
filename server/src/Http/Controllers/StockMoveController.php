<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\Locations;
use Fleetbase\Pallet\Support\Scan;
use Fleetbase\Pallet\Support\StockMoveRefused;
use Fleetbase\Pallet\Support\StockMoves;
use Illuminate\Http\Request;

/** Scanning, putting away, moving inside a warehouse and emptying a location. */
class StockMoveController extends Controller
{
    /** GET scan?code&warehouse */
    public function scan(Request $request)
    {
        return response()->json(Scan::resolve((string) $request->input('code'), $request->input('warehouse')));
    }

    /**
     * POST inventories/move
     * { rows: [{ inventory, to, quantity }], reason, note, move_reservations, allow: ['mixed','full'], dry_run }.
     */
    public function move(Request $request)
    {
        return $this->attempt(fn () => StockMoves::move((array) $request->input('rows', []), $this->options($request)));
    }

    /**
     * POST inventories/{id}/put-away { splits: [{ bin_location, quantity }] }, or one
     * { bin_location, quantity }.
     */
    public function putAway(Request $request, string $id)
    {
        return $this->attempt(function () use ($request, $id) {
            $row    = StockMoves::row($id) ?? throw new \RuntimeException('That stock row is no longer there.');
            $splits = $request->input('splits') ?: [['bin_location' => $request->input('bin_location'), 'quantity' => $request->input('quantity', $row->available_quantity)]];
            $result = StockMoves::move(array_map(fn ($split) => ['inventory' => $row->uuid, 'to' => $split['bin_location'] ?? $split['to'] ?? null, 'quantity' => (int) ($split['quantity'] ?? 0)], $splits), $this->options($request));
            $first  = $result['rows'][0];

            return $result + [
                'from' => ['uuid' => $row->uuid, 'quantity' => (int) ($row->fresh()?->quantity ?? 0)],
                'to'   => ['uuid' => $first['inventory']['uuid'] ?? null, 'location' => $first['to'], 'quantity' => $first['to_after']],
            ];
        });
    }

    /** GET inventories/put-away-queue?warehouse: what has no location yet, and what was put away today. */
    public function queue(Request $request)
    {
        $warehouse = $this->warehouse($request->input('warehouse'));
        $all       = StockMoves::queue();
        $names     = Warehouse::where('company_uuid', session('company'))->orderBy('name')->get(['uuid', 'public_id', 'name']);
        $today     = StockTransaction::where('company_uuid', session('company'))->where('transaction_type', StockMoves::PUT_AWAY)->where('quantity', '>', 0)->where('created_at', '>=', now()->startOfDay())->when($warehouse, fn ($query) => $query->where('destination_uuid', $warehouse));

        return response()->json([
            'rows'       => $all->when($warehouse, fn ($rows) => $rows->where('warehouse_uuid', $warehouse))->map(fn ($row) => $this->present($row))->values(),
            'warehouses' => $names->map(fn ($name) => ['uuid' => $name->uuid, 'id' => $name->public_id, 'name' => $name->name, 'waiting' => $all->where('warehouse_uuid', $name->uuid)->count()]),
            'today'      => ['units' => (int) (clone $today)->sum('quantity'), 'moves' => (clone $today)->count()],
        ]);
    }

    /** GET inventories/{id}/suggest-location?quantity */
    public function suggest(Request $request, string $id)
    {
        $row = StockMoves::row($id) ?? abort(404);

        return response()->json(['row' => $this->present($row)] + StockMoves::suggest($row, max(1, (int) $request->input('quantity', $row->quantity)), min(20, (int) $request->input('limit', 4))));
    }

    /** GET inventories/{id}/check-location?to&quantity&also: what stands in the way of that location */
    public function check(Request $request, string $id)
    {
        $row = StockMoves::row($id) ?? abort(404);
        $to  = Locations::find($request->input('to')) ?? Locations::scan((string) $request->input('to'), $row->warehouse_uuid) ?? Locations::scan((string) $request->input('to'));
        if (!$to) {
            return response()->json(['location' => null, 'issues' => [['kind' => 'unknown', 'level' => 'stop', 'message' => "No location is called “{$request->input('to')}”."]]]);
        }
        $load = Locations::load($to->uuid);

        return response()->json([
            'location' => ['uuid' => $to->uuid, 'id' => $to->public_id, 'name' => $to->bin_number, 'zone' => $to->zone?->code ?: $to->zone?->name, 'type' => $to->type, 'capacity' => (float) $to->capacity, 'load' => $load, 'free' => max(0, (float) $to->capacity - $load)],
            'issues'   => StockMoves::check($row, $to, max(1, (int) $request->input('quantity', $row->quantity)), (int) $request->input('also', 0)),
            'counts'   => StockMoves::openCounts([$row->uuid]),
        ]);
    }

    /** GET bin-locations/{id}/contents: the stock in one location, for emptying it */
    public function contents(string $id)
    {
        $from = Locations::find($id) ?? abort(404);
        $rows = Inventory::where('bin_location_uuid', $from->uuid)->where('quantity', '>', 0)->get();
        $best = $rows->isNotEmpty() ? StockMoves::suggest($rows->first(), (int) $rows->sum('quantity')) : ['best' => null, 'others' => []];

        return response()->json([
            'location' => ['uuid' => $from->uuid, 'id' => $from->public_id, 'name' => $from->bin_number, 'zone' => $from->zone?->code ?: $from->zone?->name, 'warehouse_uuid' => $from->warehouse_uuid, 'retired' => $from->retired_at !== null, 'blocked' => Locations::isBlocked($from)],
            'rows'     => $rows->map(fn ($row) => $this->present($row))->values(),
            'counts'   => StockMoves::openCounts($rows->pluck('uuid')->all()),
        ] + $best);
    }

    /** POST bin-locations/{id}/empty { to, block, retire, reason, note, allow, dry_run } */
    public function emptyLocation(Request $request, string $id)
    {
        return $this->attempt(fn () => StockMoves::emptyLocation(
            Locations::find($id) ?? throw new \RuntimeException('That location is no longer there.'),
            Locations::find($request->input('to')) ?? throw new \RuntimeException('Choose where everything goes.'),
            $this->options($request) + ['block' => $request->boolean('block'), 'retire' => $request->boolean('retire')],
        ));
    }

    protected function options(Request $request): array
    {
        return ['reason' => $request->input('reason'), 'note' => $request->input('note'), 'move_reservations' => $request->boolean('move_reservations'), 'allow' => (array) $request->input('allow', []), 'dry_run' => $request->boolean('dry_run')];
    }

    protected function attempt(\Closure $action)
    {
        try {
            return response()->json($action());
        } catch (StockMoveRefused $refused) {
            return response()->json(['errors' => [$refused->getMessage()], 'error' => $refused->getMessage(), 'issues' => $refused->issues], 422);
        } catch (\RuntimeException $refused) {
            return response()->json(['errors' => [$refused->getMessage()], 'error' => $refused->getMessage()], 422);
        }
    }

    protected function warehouse(?string $id): ?string
    {
        return $id ? Warehouse::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->value('uuid') : null;
    }

    protected function present(Inventory $row): array
    {
        $since = $row->received_at ?? $row->created_at;

        return [
            'uuid'           => $row->uuid, 'id' => $row->public_id, 'product' => $row->product?->name, 'product_id' => $row->product?->public_id, 'product_uuid' => $row->product_uuid, 'sku' => $row->variant?->sku ?: $row->product?->sku, 'barcode' => $row->variant?->barcode ?: $row->product?->barcode, 'variant' => $row->variant?->name,
            'lot'            => $row->lot_number ?: $row->batch?->batch_number, 'quantity' => (int) $row->quantity, 'reserved' => (int) $row->reserved_quantity, 'available' => (int) $row->available_quantity,
            'warehouse_uuid' => $row->warehouse_uuid, 'warehouse' => $row->warehouse?->name, 'location_uuid' => $row->bin_location_uuid, 'location' => $row->binLocation?->bin_number, 'zone' => $row->binLocation?->zone?->code ?: $row->binLocation?->zone?->name,
            'since'          => $since?->toIso8601String(), 'days' => $since ? (int) $since->diffInDays(now(), true) : null,
        ];
    }
}
