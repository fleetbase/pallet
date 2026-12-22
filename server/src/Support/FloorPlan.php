<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseDock;
use Fleetbase\Pallet\Models\WarehouseZone;
use Illuminate\Support\Facades\DB;

/**
 * The drawn floor plan of a warehouse: where its zones, racks and docks stand, as rectangles in
 * metres. It is kept in the warehouse's `meta.floor_plan`. Drawing is optional: whatever has no
 * shape is laid out by the screen from zone, aisle and rack codes.
 *
 * A zone and a dock are named by their uuid. A rack is not a record of its own: it is the
 * locations of one zone that share an aisle and a rack code, so it is named `zone|aisle|rack`.
 */
class FloorPlan
{
    public const KINDS = ['zone', 'rack', 'dock'];
    /** Metres: how far from the corner a shape may stand, and how small or large it may be. */
    public const REACH    = 2000;
    public const SMALLEST = 0.5;
    public const LARGEST  = 1000;

    public static function rackKey(?string $zone, ?string $aisle, ?string $rack): string
    {
        return implode('|', [$zone ?: 'none', (string) $aisle, (string) $rack]);
    }

    /**
     * Everything a shape can be drawn for at this warehouse, by kind.
     *
     * @return array{zone: array<int, string>, rack: array<int, string>, dock: array<int, string>}
     */
    public static function things(Warehouse $warehouse): array
    {
        $racks  = [];
        $noZone = false;
        foreach (BinLocation::withOnly([])->where('warehouse_uuid', $warehouse->uuid)->whereNull('retired_at')->get(['uuid', 'zone_uuid', 'bin_number', 'aisle_code', 'rack_code', 'level_code']) as $location) {
            $at     = BinLocation::positionFor($location);
            $noZone = $noZone || !$location->zone_uuid;
            if ($at['rack'] !== null && $at['rack'] !== '') {
                $racks[self::rackKey($location->zone_uuid, $at['aisle'], $at['rack'])] = true;
            }
        }

        return [
            // locations that are in no zone are drawn as one area of their own, named `none`
            'zone' => array_merge(WarehouseZone::where('warehouse_uuid', $warehouse->uuid)->pluck('uuid')->all(), $noZone ? ['none'] : []),
            'rack' => array_map('strval', array_keys($racks)),
            'dock' => WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->pluck('uuid')->all(),
        ];
    }

    /** The saved shapes that still have something to stand for. */
    public static function shapes(Warehouse $warehouse, ?array $things = null): array
    {
        $things ??= self::things($warehouse);
        $saved = data_get($warehouse->meta, 'floor_plan.shapes');

        return array_values(array_filter(is_array($saved) ? $saved : [], fn ($shape) => is_array($shape) && in_array($shape['kind'] ?? null, self::KINDS, true) && in_array((string) ($shape['ref'] ?? ''), $things[$shape['kind']], true)));
    }

    /** What the plan screen reads: the floor as the heat grid reads it, the docks, and what has been drawn. */
    public static function view(?string $id): array
    {
        $floor     = LocationViews::floor($id);
        $warehouse = $floor['warehouse'] ? Warehouses::find($floor['warehouse']['uuid']) : null;
        if (!$warehouse) {
            return $floor + ['docks' => [], 'plan' => null, 'refusal' => null];
        }
        $plan = (array) data_get($warehouse->meta, 'floor_plan', []);

        return $floor + [
            'docks' => WarehouseDock::where('warehouse_uuid', $warehouse->uuid)->orderBy('dock_number')->get()->map(fn ($dock) => ['uuid' => $dock->uuid, 'public_id' => $dock->public_id, 'number' => $dock->dock_number, 'direction' => $dock->direction ?: 'both', 'type' => $dock->type, 'status' => $dock->status ?: 'available'])->all(),
            'plan'  => [
                'shapes'   => self::shapes($warehouse),
                'saved_at' => $plan['saved_at'] ?? null,
                'saved_by' => ($plan['saved_by_uuid'] ?? null) ? DB::table('users')->where('uuid', $plan['saved_by_uuid'])->value('name') : null,
            ],
            'refusal' => Warehouses::refusal($warehouse, 'structure'),
        ];
    }

    /**
     * Saves the plan as the shapes given: what is left out goes back to being laid out by the screen.
     * A shape for something that is no longer at the warehouse is left out and counted.
     *
     * @return array{shapes: array<int, array>, dropped: int, saved_at: string}
     *
     * @throws \InvalidArgumentException with a sentence that says what to do
     */
    public static function save(Warehouse $warehouse, array $shapes): array
    {
        if (count($shapes) > 5000) {
            throw new \InvalidArgumentException('A plan holds up to 5,000 shapes. Draw fewer racks, or leave the rest to be laid out automatically.');
        }
        $things  = self::things($warehouse);
        $kept    = [];
        $dropped = 0;
        foreach ($shapes as $shape) {
            $kind = is_array($shape) ? ($shape['kind'] ?? null) : null;
            if (!in_array($kind, self::KINDS, true)) {
                throw new \InvalidArgumentException('A shape on the plan is a zone, a rack or a dock. Reload the plan and try again.');
            }
            $ref = (string) ($shape['ref'] ?? '');
            if (!in_array($ref, $things[$kind], true)) {
                $dropped++;
                continue;
            }
            $box = [];
            foreach (['x', 'y', 'w', 'h'] as $side) {
                if (!is_numeric($shape[$side] ?? null)) {
                    throw new \InvalidArgumentException('Every shape needs a place and a size in metres. Reload the plan and try again.');
                }
                $box[$side] = round((float) $shape[$side], 2);
            }
            if (abs($box['x']) > self::REACH || abs($box['y']) > self::REACH) {
                throw new \InvalidArgumentException('A shape stands more than ' . self::REACH . ' m from the corner of the plan. Move it closer.');
            }
            if (min($box['w'], $box['h']) < self::SMALLEST || max($box['w'], $box['h']) > self::LARGEST) {
                throw new \InvalidArgumentException('A shape is between ' . self::SMALLEST . ' m and ' . self::LARGEST . ' m on each side. Resize it.');
            }
            $kept["{$kind}:{$ref}"] = ['kind' => $kind, 'ref' => $ref] + $box;
        }
        $kept = array_values($kept);
        $at   = now()->toIso8601String();

        DB::transaction(function () use ($warehouse, $kept, $at) {
            // only this key of `meta` is written, on the row as it is now: rules, docks and labels live beside it
            $row       = Warehouse::withOnly([])->where('uuid', $warehouse->uuid)->lockForUpdate()->firstOrFail();
            $before    = count((array) data_get($row->meta, 'floor_plan.shapes', []));
            $row->meta = array_merge((array) $row->meta, ['floor_plan' => ['version' => 1, 'unit' => 'm', 'shapes' => $kept, 'saved_at' => $at, 'saved_by_uuid' => session('user')]]);
            $row->save();
            $warehouse->meta = $row->meta;
            Warehouses::note($warehouse, $kept ? 'Floor plan saved' : 'Floor plan cleared', ['shapes' => $before], ['shapes' => count($kept)]);
        });

        return ['shapes' => $kept, 'dropped' => $dropped, 'saved_at' => $at];
    }
}
