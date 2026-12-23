<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Pallet\Http\Filter\ProductFilter;
use Fleetbase\Pallet\Models\ChangeSet;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Support\ProductChanges;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Changes to many products at once. Each call takes `ids`, or `all` with the list's own
 * filters, and `dry_run` to preview. Nothing stops the rest: every product reports its
 * own outcome, and what was applied can be undone for a day.
 */
class ProductBulkController extends PalletResourceController
{
    public $resource = 'product';

    public const LIMIT = 2000;

    /** POST products/bulk { ids | all, changes, dry_run, label } */
    public function update(Request $request)
    {
        try {
            return response()->json(ProductChanges::run($this->products($request), (array) $request->input('changes', []), $request->boolean('dry_run'), $request->input('label')));
        } catch (ModelNotFoundException $e) {
            return response()->error('That category or supplier no longer exists.', 422);
        } catch (\PDOException $e) {
            throw $e;
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }
    }

    /** POST products/bulk/end { ids | all, action: archive|delete, dry_run } */
    public function end(Request $request)
    {
        $action = $request->input('action');
        if (!in_array($action, ['archive', 'delete'])) {
            return response()->error('Choose archive or delete.', 422);
        }

        return response()->json(ProductChanges::end($this->products($request), $action, $request->boolean('dry_run')));
    }

    /** GET change-sets/{id}: what a bulk change or import did. */
    public function show(string $id)
    {
        $set = $this->set($id);

        return response()->json(['id' => $set->uuid, 'type' => $set->type, 'label' => $set->label, 'status' => $set->status, 'summary' => $set->summary, 'rows' => $set->rows, 'undo_until' => $set->undo_until?->toIso8601String(), 'can_undo' => $set->can_undo]);
    }

    /** POST change-sets/{id}/undo */
    public function undo(string $id)
    {
        $set = $this->set($id);
        if (!$set->can_undo) {
            return response()->error($set->status === 'undone' ? 'This was already undone.' : 'The time to undo this has passed.', 422);
        }

        try {
            return response()->json($set->undo());
        } catch (\RuntimeException $e) {
            return response()->error($e->getMessage(), 422);
        }
    }

    protected function set(string $id): ChangeSet
    {
        return ChangeSet::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** @return Collection<int, Product> */
    protected function products(Request $request): Collection
    {
        $query = Product::query()->without(['files', 'photo']);
        if ($request->boolean('all')) {
            $filters = Request::create('/', 'GET', (array) $request->input('filters', []));
            $filters->setLaravelSession($request->session());
            $query = (new ProductFilter($filters))->apply($query);
        } else {
            $ids = (array) $request->input('ids', []);
            $query->where('company_uuid', session('company'))->where(fn ($where) => $where->whereIn('uuid', $ids)->orWhereIn('public_id', $ids));
        }

        return $query->orderBy('name')->limit(self::LIMIT)->get();
    }
}
