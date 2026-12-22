<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\WarehouseZone;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\LocationChanges;
use Fleetbase\Pallet\Support\Locations;
use Fleetbase\Pallet\Support\LocationViews;
use Fleetbase\Pallet\Support\StockMoveRefused;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;

/** The zones and locations window, the location and zone sheets, and the flows that change locations. */
class LocationFlowController extends Controller
{
    /** GET bin-locations/table?warehouse&zone&aisle&rack&type&view&query&sort&page&limit */
    public function table(Request $request)
    {
        return response()->json(LocationViews::table($request->all()));
    }

    /** GET bin-locations/counts: per tab, the warehouse the window is on, and the last bulk-create */
    public function counts(Request $request)
    {
        return response()->json(LocationViews::counts($request->all()));
    }

    /** GET bin-locations/tree */
    public function tree()
    {
        return response()->json(LocationViews::tree());
    }

    /** GET bin-locations/floor?warehouse */
    public function floor(Request $request)
    {
        return response()->json(LocationViews::floor($request->input('warehouse')));
    }

    /** GET bin-locations/choose?warehouse&ids&zone…: the locations a flow was opened for, as the list shows them */
    public function choose(Request $request)
    {
        $ids = array_filter(explode(',', (string) $request->input('ids')));

        return response()->json(['locations' => $ids ? LocationViews::rows(BinLocation::where('company_uuid', session('company'))->where(fn ($query) => $query->whereIn('uuid', $ids)->orWhereIn('public_id', $ids))->orderBy('bin_number')->get()) : LocationViews::table(['limit' => 500] + $request->all())['data']]);
    }

    /** GET bin-locations/room?warehouse&quantity&near&except: locations with room, nearest first */
    public function room(Request $request)
    {
        $near      = Locations::find($request->input('near'));
        $warehouse = LocationViews::warehouse($near?->warehouse_uuid ?? $request->input('warehouse'));

        return response()->json(['locations' => $warehouse ? Locations::suggest($warehouse->uuid, max(1, (int) $request->input('quantity', 1)), $near, array_filter(explode(',', (string) $request->input('except'))), min(20, (int) $request->input('limit', 5))) : []]);
    }

    /** GET bin-locations/{id}/insight */
    public function location(string $id)
    {
        return response()->json(LocationViews::location($this->open($id, 'see')));
    }

    /** GET bin-locations/{id}/movements?page */
    public function movements(Request $request, string $id)
    {
        $location = $this->open($id, 'see');
        $page     = max(1, (int) $request->input('page', 1));

        return response()->json(['movements' => LocationViews::movements($location, 25, ($page - 1) * 25), 'total' => LocationViews::ledger($location)->count()]);
    }

    /** GET warehouse-zones/{id}/insight */
    public function zone(string $id)
    {
        return response()->json(LocationViews::zone($this->openZone($id)));
    }

    /** POST warehouse-zones/save { id?, warehouse, name, code, type, … } */
    public function saveZone(Request $request)
    {
        return $this->attempt(function () use ($request) {
            $this->allow($request->input('id') ? $this->openZone($request->input('id'))->warehouse_uuid : $request->input('warehouse'));

            return LocationChanges::saveZone($request->all());
        });
    }

    /** POST warehouse-zones/{id}/remove */
    public function removeZone(string $id)
    {
        return $this->attempt(function () use ($id) {
            $this->allow($this->openZone($id)->warehouse_uuid);

            return LocationChanges::removeZone($id);
        });
    }

    /** POST bin-locations/bulk { warehouse, zone, pattern, aisles, racks, shelves, bins, defaults, priority_by, barcode, skip, dry_run } */
    public function bulk(Request $request)
    {
        return $this->attempt(function () use ($request) {
            $this->allow($request->input('warehouse'));

            return LocationChanges::bulk($request->all(), $request->boolean('dry_run'));
        });
    }

    /** POST bin-locations/save { id?, warehouse, … } */
    public function save(Request $request)
    {
        return $this->attempt(function () use ($request) {
            $request->input('id') ? $this->open($request->input('id')) : $this->allow($request->input('warehouse'));

            return LocationChanges::save($request->all());
        });
    }

    /** POST bin-locations/capacity { rows: [{ id, capacity, max_weight, dimensions, topup_min, topup_max }] } */
    public function capacity(Request $request)
    {
        return $this->attempt(function () use ($request) {
            $rows = (array) $request->input('rows', []);
            $this->all(array_column($rows, 'id'));

            return LocationChanges::capacity($rows);
        });
    }

    /** POST bin-locations/barcodes { codes: { id: code } } */
    public function barcodes(Request $request)
    {
        return $this->attempt(function () use ($request) {
            $codes = (array) $request->input('codes', []);
            $this->all(array_keys($codes));

            return LocationChanges::barcodes($codes);
        });
    }

    /** POST bin-locations/block { ids, reason, until, stops, note, dry_run } */
    public function block(Request $request)
    {
        return $this->attempt(fn () => LocationChanges::block($this->all($request->input('ids', [])), $request->only(['reason', 'until', 'stops', 'note']), $request->boolean('dry_run')));
    }

    /** POST bin-locations/unblock { ids, count_first, dry_run } */
    public function unblock(Request $request)
    {
        return $this->attempt(fn () => LocationChanges::unblock($this->all($request->input('ids', [])), $request->boolean('count_first'), $request->boolean('dry_run')));
    }

    /** POST bin-locations/retire { ids, reason, keep_code, dry_run } */
    public function retire(Request $request)
    {
        return $this->attempt(function () use ($request) {
            $ids = $this->all($request->input('ids', []));
            if (!$request->boolean('dry_run')) {
                foreach ($this->warehouses as $warehouse) {
                    if ($refusal = Access::isInstalled() ? Access::refusal('retire bin-location') : null) {
                        throw new \RuntimeException($refusal);
                    }
                }
            }

            return LocationChanges::retire($ids, $request->only(['reason', 'keep_code']), $request->boolean('dry_run'));
        });
    }

    /** POST bin-locations/restore { ids } */
    public function restore(Request $request)
    {
        return $this->attempt(fn () => LocationChanges::restore($this->all($request->input('ids', []))));
    }

    /** POST bin-locations/{id}/redirect { to }: no default or put-away rule names it any more */
    public function redirect(Request $request, string $id)
    {
        return $this->attempt(fn () => LocationChanges::redirect($this->open($id), $request->input('to')));
    }

    /** POST bin-locations/{id}/uncount: leave it out of open counts */
    public function uncount(string $id)
    {
        return $this->attempt(fn () => LocationChanges::uncount($this->open($id)));
    }

    /** POST bin-locations/{id}/plan { rows: [{ inventory, quantity }] }: where each could go, by the put-away rules */
    public function plan(Request $request, string $id)
    {
        return $this->attempt(fn () => ['lines' => LocationViews::plan($this->open($id, 'see'), (array) $request->input('rows', []))]);
    }

    /** POST bin-locations/{id}/move { rows: [{ inventory, to, quantity }], move_reservations, allow, reason, note, finish, dry_run } */
    public function move(Request $request, string $id)
    {
        return $this->attempt(function () use ($request, $id) {
            $location = $this->open($id, 'move');
            if ($request->input('finish.action')) {
                $this->allow($location->warehouse_uuid);
            }

            return LocationChanges::moveOut($location, $request->all(), $request->boolean('dry_run'));
        });
    }

    /* ── Who may ────────────────────────────────────────────────────────── */

    private array $warehouses = [];

    private function allow(?string $warehouse, string $ability = 'structure'): void
    {
        $record = LocationViews::warehouse($warehouse ?: '-');
        if (!$record) {
            throw new \RuntimeException('Choose a warehouse.');
        }
        if ($refusal = Warehouses::refusal($record, $ability)) {
            throw new \RuntimeException($refusal);
        }
        $this->warehouses[$record->uuid] = $record;
    }

    private function open(string $id, string $ability = 'structure'): BinLocation
    {
        $location = Locations::find($id) ?? abort(404, 'That location is not there any more.');
        $this->allow($location->warehouse_uuid, $ability);

        return $location;
    }

    private function openZone(string $id): WarehouseZone
    {
        return WarehouseZone::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** The ids back, once this person may change the structure of every warehouse they are in. */
    private function all($ids): array
    {
        $ids = array_values((array) $ids);
        foreach (LocationChanges::pick($ids)->pluck('warehouse_uuid')->unique() as $warehouse) {
            $this->allow($warehouse);
        }

        return $ids;
    }

    private function attempt(\Closure $action)
    {
        try {
            return response()->json($action());
        } catch (StockMoveRefused $refused) {
            return response()->json(['errors' => [$refused->getMessage()], 'error' => $refused->getMessage(), 'issues' => $refused->issues], 422);
        } catch (\RuntimeException $refused) {
            if ($refused instanceof \PDOException || $refused instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                throw $refused;
            }

            return response()->error($refused->getMessage(), 422);
        }
    }
}
