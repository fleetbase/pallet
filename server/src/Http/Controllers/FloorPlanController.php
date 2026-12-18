<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Support\FloorPlan;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;

/** The drawn floor plan of a warehouse: reading it with the floor it is drawn over, saving and clearing it. */
class FloorPlanController extends Controller
{
    /** GET bin-locations/floor-plan?warehouse */
    public function show(Request $request)
    {
        return response()->json(FloorPlan::view($request->input('warehouse')));
    }

    /** PUT warehouses/{id}/floor-plan { shapes: [{ kind, ref, x, y, w, h }] } */
    public function save(Request $request, string $id)
    {
        return $this->write($id, (array) $request->input('shapes', []));
    }

    /** DELETE warehouses/{id}/floor-plan: back to the plan laid out from the structure */
    public function clear(string $id)
    {
        return $this->write($id, []);
    }

    private function write(string $id, array $shapes)
    {
        $warehouse = Warehouses::find($id);
        if ($refusal = Warehouses::refusal($warehouse, 'structure')) {
            return response()->json(['errors' => [$refusal]], 403);
        }
        try {
            return response()->json(FloorPlan::save($warehouse, $shapes));
        } catch (\InvalidArgumentException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }
}
