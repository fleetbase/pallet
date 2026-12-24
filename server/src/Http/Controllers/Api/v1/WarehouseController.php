<?php

namespace Fleetbase\Pallet\Http\Controllers\Api\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Exceptions\DeletionRefusedException;
use Fleetbase\Pallet\Http\Requests\CreateWarehouseRequest;
use Fleetbase\Pallet\Http\Requests\UpdateWarehouseRequest;
use Fleetbase\Pallet\Http\Resources\v1\DeletedResource;
use Fleetbase\Pallet\Http\Resources\v1\Warehouse as WarehouseResource;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WarehouseController extends Controller
{
    /**
     * Company, creator and place linkage are assigned by Pallet, not by the caller.
     */
    protected array $writable = [
        'name',
        'code',
        'type',
        'status',
        'capacity',
        'floor_area_sqm',
        'operating_hours',
        'timezone',
        'phone',
        'email',
        'total_docks',
        'is_default',
        'meta',
    ];

    public function create(CreateWarehouseRequest $request)
    {
        $input = $this->input($request);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        $input['company_uuid'] = session('company');

        return new WarehouseResource(Warehouse::create($input)->fresh(['place']));
    }

    public function update($id, UpdateWarehouseRequest $request)
    {
        try {
            $warehouse = Warehouse::findRecordOrFail($id);
        } catch (ModelNotFoundException $exception) {
            return $this->notFound();
        }

        $input = $this->input($request, $warehouse->status);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        $warehouse->update($input);

        return new WarehouseResource($warehouse->fresh(['place']));
    }

    /**
     * The stock item count is loaded here rather than on the model: $withCount does
     * not survive searchBuilder()'s select(['*']).
     */
    public function query(Request $request)
    {
        return WarehouseResource::collection(
            Warehouse::queryWithRequest($request, function ($query) {
                $query->withCount('inventories');
            })
        );
    }

    public function find($id, Request $request)
    {
        try {
            $warehouse = Warehouse::findRecordOrFail($id, ['place'], ['*'], function ($query) {
                $query->withCount('inventories');
            });
        } catch (ModelNotFoundException $exception) {
            return $this->notFound();
        }

        return new WarehouseResource($warehouse);
    }

    public function delete($id, Request $request)
    {
        try {
            $warehouse = Warehouse::findRecordOrFail($id);
        } catch (ModelNotFoundException $exception) {
            return $this->notFound();
        }

        try {
            $warehouse->delete();
        } catch (DeletionRefusedException $exception) {
            return response()->json(['error' => $exception->getMessage()], 422);
        }

        return new DeletedResource($warehouse);
    }

    /**
     * The fields to write. `is_active` is not stored on its own: it says whether `status`
     * is active, so sending it sets the status. A warehouse already out of service for
     * another reason (under-maintenance, closed) keeps that reason when told it is not active.
     */
    protected function input(Request $request, ?string $current = null): array|JsonResponse
    {
        $input = $request->only($this->writable);

        if (!$request->filled('is_active')) {
            return $input;
        }

        $isActive = $request->boolean('is_active');

        if ($request->filled('status')) {
            return $isActive === ($request->input('status') === 'active')
                ? $input
                : response()->json(['error' => 'The is_active and status fields contradict each other. Send one of them.'], 422);
        }

        if ($isActive || !$current || $current === 'active') {
            $input['status'] = $isActive ? 'active' : 'inactive';
        }

        return $input;
    }

    protected function notFound(): JsonResponse
    {
        return response()->json(['error' => 'Warehouse resource not found.'], 404);
    }
}
