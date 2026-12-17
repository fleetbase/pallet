<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\FleetbaseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PalletResourceController extends FleetbaseController
{
    /**
     * The package namespace used to resolve from.
     */
    public string $namespace = '\\Fleetbase\\Pallet';

    /** A record that refuses to go says why, instead of answering 500. */
    public function deleteRecord($id, Request $request)
    {
        try {
            return parent::deleteRecord($id, $request);
        } catch (\RuntimeException $e) {
            if ($e instanceof \Illuminate\Database\QueryException) {
                throw $e;
            }

            return response()->error($e->getMessage(), 422);
        }
    }

    /**
     * Counts per status for a list's saved-view tabs.
     *
     * One query grouped by status over the company's live records, so each tab's number is
     * what that tab lists. Scoped to a warehouse when one is given and the resource has a
     * warehouse: its own warehouse_uuid, or either end of a transfer.
     *
     * GET {resource}/status-counts?warehouse=
     */
    public function statusCounts(Request $request)
    {
        $model = $this->model;
        $table = $model->getTable();

        if (!Schema::hasColumn($table, 'status')) {
            return response()->json(['total' => $model->newQuery()->where("{$table}.company_uuid", session('company'))->count(), 'statuses' => (object) []]);
        }

        $query     = $model->newQuery()->where("{$table}.company_uuid", session('company'));
        $warehouse = $request->input('warehouse');
        if ($warehouse) {
            $columns = array_values(array_filter(['warehouse_uuid', 'from_warehouse_uuid', 'to_warehouse_uuid'], fn ($column) => Schema::hasColumn($table, $column)));
            if ($columns) {
                $query->where(function ($where) use ($columns, $table, $warehouse) {
                    foreach ($columns as $column) {
                        $where->orWhere("{$table}.{$column}", $warehouse);
                    }
                });
            }
        }

        $statuses = $query->toBase()->selectRaw("{$table}.status as status, COUNT(*) as aggregate")->groupBy("{$table}.status")->pluck('aggregate', 'status')->map(fn ($count) => (int) $count);

        return response()->json([
            'total'    => (int) $statuses->sum(),
            'statuses' => (object) $statuses->filter(fn ($count, $status) => $status !== '')->all(),
        ]);
    }
}
