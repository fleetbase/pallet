<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\KitBuild;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Support\KitBuilds;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;

/** Kit builds: KB- documents from draft, through picked, to built; and the same for taking kits apart. */
class KitBuildController extends Controller
{
    /** GET kit-builds?view=&query=&warehouse=&page=&limit= */
    public function index(Request $request)
    {
        $found = $this->found($request)->with(['kit', 'warehouse', 'binLocation', 'createdBy', 'builtBy'])->orderByDesc('id')->paginate(min(200, max(1, (int) $request->input('limit', 50))));

        return response()->json(['data' => collect($found->items())->map(fn ($build) => $this->row($build)), 'meta' => ['total' => $found->total(), 'current_page' => $found->currentPage(), 'per_page' => $found->perPage(), 'last_page' => $found->lastPage(), 'from' => $found->firstItem() ?? 0, 'to' => $found->lastItem() ?? 0]]);
    }

    /** GET kit-builds/counts */
    public function counts(Request $request)
    {
        $rows = $this->found($request, false)->toBase()->get(['kind', 'status']);

        return response()->json(['all' => $rows->count(), 'open' => $rows->where('status', '!=', 'built')->count(), 'built' => $rows->where('kind', 'build')->where('status', 'built')->count(), 'broken' => $rows->where('kind', 'break')->where('status', 'built')->count(), 'kits' => Product::where('company_uuid', session('company'))->where('is_kit', true)->count()]);
    }

    /** GET kit-builds/plan?kit=&warehouse=&quantity= */
    public function plan(Request $request)
    {
        $kit = Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $request->input('kit'))->orWhere('public_id', $request->input('kit')))->firstOrFail();

        return response()->json(KitBuilds::plan($kit, max(1, (int) $request->input('quantity', 1)), Warehouses::find($request->input('warehouse'))->uuid));
    }

    /** GET kit-builds/{id} */
    public function show(string $id)
    {
        $build = $this->build($id);
        $plan  = $build->status === 'built' ? null : KitBuilds::plan($build->kit, max(1, $build->quantity), $build->warehouse_uuid);
        $rows  = StockTransaction::with(['product', 'binLocation'])->where('company_uuid', session('company'))->where('meta->kit_build', $build->number)->orderBy('id')->get();

        return response()->json(['build' => $this->row($build) + [
            'kit_row'  => ['uuid' => $build->kit->uuid, 'public_id' => $build->kit->public_id, 'name' => $build->kit->name, 'sku' => $build->kit->sku, 'currency' => $build->kit->currency, 'is_kit' => true, 'pick_as_one' => data_get($build->kit->meta, 'kit_rules.pick_as_one')],
            'place'    => $build->binLocation ? ['uuid' => $build->bin_location_uuid, 'public_id' => $build->binLocation->public_id, 'bin_number' => $build->binLocation->bin_number] : null,
            'site'     => ['uuid' => $build->warehouse_uuid, 'public_id' => $build->warehouse?->public_id, 'name' => $build->warehouse?->name],
            'lines'    => $build->lines ?? [], 'note' => $build->note, 'plan' => $plan, 'on_hand' => data_get($build->meta, 'on_hand'), 'row' => $build->inventory_uuid,
            'ledger'   => $rows->map(fn ($row) => ['id' => $row->public_id, 'type' => $row->transaction_type, 'product' => $row->product?->name, 'location' => $row->binLocation?->bin_number, 'lot' => $row->lot_number, 'change' => (int) $row->quantity, 'balance' => $row->balance_after]),
            'trail'    => Audit::with('performedBy')->where('auditable_uuid', $build->uuid)->orderByDesc('id')->get()->map(fn ($event) => ['id' => $event->public_id, 'action' => $event->action, 'by' => $event->performedBy?->name, 'at' => $event->created_at?->toIso8601String()]),
        ]]);
    }

    /** POST kit-builds { kind, kit, warehouse, quantity, location, row, labour_cost, reason, note, lines, post } */
    public function store(Request $request)
    {
        return $this->answer(function () use ($request) {
            $build = KitBuilds::save(null, $request->all());

            return $request->boolean('post') ? KitBuilds::post($build) : $build;
        });
    }

    /** PUT kit-builds/{id} */
    public function update(Request $request, string $id)
    {
        return $this->answer(fn () => KitBuilds::save($this->build($id), $request->all()));
    }

    /** POST kit-builds/{id}/pick: the components are off the shelf and at the bench */
    public function pick(string $id)
    {
        return $this->answer(function () use ($id) {
            $build = $this->build($id);
            if ($build->status !== 'draft') {
                throw new \RuntimeException("{$build->number} is past picking.");
            }
            $build->fill(['status' => 'picked', 'picked_at' => now()])->save();

            return $build;
        });
    }

    /** POST kit-builds/{id}/build */
    public function post(string $id)
    {
        return $this->answer(fn () => KitBuilds::post($this->build($id)));
    }

    /** DELETE kit-builds/{id}: a draft that will not be built */
    public function destroy(string $id)
    {
        $build = $this->build($id);
        if ($build->status === 'built') {
            return response()->error("{$build->number} is built. Break the kits instead.", 422);
        }
        $build->delete();

        return response()->json(['number' => $build->number]);
    }

    private function answer(\Closure $action)
    {
        try {
            return response()->json(['build' => $this->row(\Illuminate\Support\Facades\DB::transaction($action)->fresh(['kit', 'warehouse', 'binLocation', 'createdBy', 'builtBy']))]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $missing) {
            return response()->error('Choose a warehouse.', 422);
        } catch (\RuntimeException $refused) {
            if ($refused instanceof \Illuminate\Database\QueryException) {
                throw $refused;
            }

            return response()->error($refused->getMessage(), 422);
        }
    }

    private function build(string $id): KitBuild
    {
        return KitBuild::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('number', $id))->firstOrFail();
    }

    private function found(Request $request, bool $byView = true)
    {
        return KitBuild::where('company_uuid', session('company'))
            ->when($byView ? $request->input('view') : null, fn ($query, $view) => match ($view) {
                'open'   => $query->where('status', '!=', 'built'),
                'built'  => $query->where('kind', 'build')->where('status', 'built'),
                'broken' => $query->where('kind', 'break')->where('status', 'built'),
                default  => $query,
            })
            ->when($request->input('warehouse'), fn ($query, $id) => $query->whereHas('warehouse', fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)))
            ->when($request->input('product'), fn ($query, $id) => $query->whereHas('kit', fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)))
            ->when(trim((string) $request->input('query')), fn ($query, $text) => $query->where(fn ($where) => $where->where('number', 'like', "%{$text}%")->orWhereHas('kit', fn ($kit) => $kit->where('name', 'like', "%{$text}%")->orWhere('sku', 'like', "%{$text}%"))));
    }

    private function row(KitBuild $build): array
    {
        return ['uuid' => $build->uuid, 'public_id' => $build->public_id, 'number' => $build->number, 'name' => $build->number, 'kind' => $build->kind, 'status' => $build->status, 'state' => $build->status === 'built' && $build->kind === 'break' ? 'broken' : $build->status, 'kit' => $build->kit?->name, 'kit_id' => $build->kit?->public_id, 'sku' => $build->kit?->sku, 'warehouse' => $build->warehouse?->name, 'warehouse_id' => $build->warehouse?->public_id, 'location' => $build->binLocation?->bin_number, 'quantity' => $build->quantity, 'labour_cost' => $build->labour_cost, 'unit_cost' => $build->unit_cost, 'currency' => $build->currency, 'reason' => $build->reason, 'by' => $build->builtBy?->name ?? $build->createdBy?->name, 'at' => ($build->built_at ?? $build->created_at)?->toIso8601String()];
    }
}
