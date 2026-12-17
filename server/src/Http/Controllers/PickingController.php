<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\Wave;
use Fleetbase\Pallet\Models\WaveTemplate;
use Fleetbase\Pallet\Support\Fulfilment;
use Fleetbase\Pallet\Support\OrderAllocation;
use Fleetbase\Pallet\Support\Picking;
use Fleetbase\Pallet\Support\SalesDocument;
use Fleetbase\Pallet\Support\Selling;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Warehouses;
use Fleetbase\Pallet\Support\Waves;
use Illuminate\Http\Request;

/** Waves, pick lists and the screen a list is walked from. */
class PickingController extends Controller
{
    /* ── Waves ────────────────────────────────────────────────────────── */

    /** GET picking/waves?view&query&warehouse&sort&page&limit */
    public function waves(Request $request)
    {
        $query = $this->wavesOf($request, $request->input('view'));
        StockControl::sort($query, $request->input('sort'), ['number' => 'wave_number', 'name' => 'name', 'created_at' => 'created_at'], '-created_at');
        $page = $query->orderByDesc('id')->paginate(min(200, max(1, (int) $request->input('limit', 50))));
        $sums = Waves::sums(collect($page->items())->pluck('uuid')->all());

        return response()->json(['data' => collect($page->items())->map(fn ($wave) => Waves::row($wave, $sums[$wave->uuid] ?? null))->values(), 'meta' => ['total' => $page->total(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage()]]);
    }

    private function wavesOf(Request $request, ?string $view)
    {
        $units = fn ($query) => $query->selectRaw('1')->from('pallet_pick_lists as l')->join('pallet_pick_list_items as i', 'i.pick_list_uuid', '=', 'l.uuid')->whereColumn('l.wave_uuid', 'pallet_waves.uuid')->whereNull('l.deleted_at')->whereNull('i.deleted_at')->whereNotIn('l.status', Fulfilment::GONE_LISTS);
        $begun = fn ($query) => $units($query)->where(fn ($where) => $where->where('i.quantity_picked', '>', 0)->orWhere('l.status', 'in_progress'));
        $query = Wave::withOnly(['warehouse'])->where('company_uuid', session('company'))->whereNotIn('status', Fulfilment::GONE_LISTS)->when($request->input('warehouse'), fn ($where, $warehouse) => $where->where('warehouse_uuid', $warehouse));
        $kept  = fn ($where) => $where->whereNotNull('options->orders')->orWhereExists($units);
        match ($view) {
            'pending'     => $query->where('status', 'pending')->where($kept),
            'released'    => $query->where('status', 'released')->whereExists($units)->whereNotExists($begun),
            'in_progress' => $query->where(fn ($where) => $where->where('status', 'in_progress')->orWhere(fn ($released) => $released->where('status', 'released')->whereExists($begun)))->whereExists($units),
            'done'        => $query->where('status', 'completed')->whereExists($units),
            'empty'       => $query->where(fn ($where) => $where->where(fn ($pending) => $pending->where('status', 'pending')->whereNull('options->orders')->whereNotExists($units))->orWhere(fn ($other) => $other->where('status', '!=', 'pending')->whereNotExists($units))),
            default       => null,
        };
        if ($search = $request->input('query')) {
            $like = StockControl::like($search);
            $query->where(fn ($where) => $where->where('wave_number', 'like', $like)->orWhere('name', 'like', $like)->orWhere('public_id', 'like', $like)->orWhereIn('uuid', PickList::withOnly([])->where('pick_list_number', 'like', $like)->whereNotNull('wave_uuid')->select('wave_uuid')));
        }

        return $query;
    }

    /** GET picking/waves/stats */
    public function waveStats(Request $request)
    {
        return response()->json(collect(['pending', 'released', 'in_progress', 'done', 'empty'])->mapWithKeys(fn ($view) => [$view => $this->wavesOf($request, $view)->count()]));
    }

    /** GET picking/waves/form?warehouse: what the rules can be about, with the templates kept. */
    public function waveForm(Request $request)
    {
        $zones = $request->input('warehouse') ? \Fleetbase\Pallet\Models\WarehouseZone::where('warehouse_uuid', $request->input('warehouse'))->orderBy('code')->orderBy('name')->get()->map(fn ($zone) => ['uuid' => $zone->uuid, 'name' => $zone->code ?: $zone->name])->values() : [];
        $staff = StockControl::staff();

        return response()->json([
            'zones'     => $zones, 'channels' => collect(SalesDocument::channels())->values(), 'staff' => $staff->values(), 'templates' => WaveTemplate::where('company_uuid', session('company'))->orderBy('name')->get()->map(fn ($one) => ['uuid' => $one->uuid, 'name' => $one->name, 'rules' => $one->rules, 'options' => $one->options]), 'number' => Fulfilment::next('WAVE-', 'pallet_waves', 'wave_number'),
            'customers' => SalesOrder::withOnly(['customer'])->where('company_uuid', session('company'))->whereIn('status', OrderAllocation::OPEN)->whereNotNull('customer_uuid')->get()->map(fn ($order) => $order->customer ? ['id' => $order->customer->public_id, 'name' => $order->customer->name] : null)->filter()->unique('id')->sortBy('name')->values(), 'refusal' => Fulfilment::refusal('create wave'),
        ]);
    }

    /** POST picking/waves/preview */
    public function preview(Request $request)
    {
        return StockControl::attempt(fn () => Waves::preview($request->all()));
    }

    /** POST picking/waves */
    public function createWave(Request $request)
    {
        return StockControl::attempt(fn () => Waves::show(Waves::create($request->all())->refresh()));
    }

    public function saveTemplate(Request $request)
    {
        return StockControl::attempt(function () use ($request) {
            Fulfilment::allow('create wave');
            $name = trim((string) $request->input('name')) ?: throw new \RuntimeException('Give the template a name.');
            $one  = WaveTemplate::updateOrCreate(['company_uuid' => session('company'), 'name' => $name], ['rules' => Waves::rules($request->input('rules')), 'options' => Waves::options($request->all()) + ['grouping' => $request->input('grouping')], 'created_by_uuid' => session('user')]);

            return ['uuid' => $one->uuid, 'name' => $one->name, 'rules' => $one->rules, 'options' => $one->options];
        });
    }

    public function deleteTemplate(string $id)
    {
        return StockControl::attempt(function () use ($id) {
            Fulfilment::allow('create wave');
            WaveTemplate::where('company_uuid', session('company'))->where('uuid', $id)->firstOrFail()->delete();

            return ['status' => 'deleted'];
        });
    }

    public function wave(string $id)
    {
        return response()->json(Waves::show(Waves::find($id)));
    }

    public function releasing(string $id)
    {
        return StockControl::attempt(fn () => Waves::releasing(Waves::find($id)));
    }

    /** POST picking/waves/{id}/release { answer?: without|rerun } */
    public function release(Request $request, string $id)
    {
        return StockControl::attempt(fn () => Waves::show(Waves::release(Waves::find($id), $request->input('answer'))->refresh()));
    }

    public function completeWave(string $id)
    {
        return StockControl::attempt(fn () => Waves::show(Waves::complete(Waves::find($id))->refresh()));
    }

    public function cancelWave(string $id)
    {
        return StockControl::attempt(fn () => Waves::show(Waves::cancel(Waves::find($id))->refresh()));
    }

    /* ── Pick lists ───────────────────────────────────────────────────── */

    /** GET picking/lists?view&query&warehouse&picker&wave&sort&page&limit */
    public function lists(Request $request)
    {
        $query = Picking::only($this->listsOf($request), $request->input('view'));
        StockControl::sort($query, $request->input('sort'), ['number' => 'pick_list_number', 'created_at' => 'created_at', 'priority' => 'priority'], '-created_at');

        return StockControl::page($request, $query->orderByDesc('id'), fn ($list) => Picking::row($list));
    }

    private function listsOf(Request $request)
    {
        $picker = $request->input('picker');
        $query  = PickList::withOnly(['items.binLocation'])->where('company_uuid', session('company'))->when($request->input('warehouse'), fn ($where, $warehouse) => $where->where('warehouse_uuid', $warehouse))->when($request->input('wave'), fn ($where, $wave) => $where->where('wave_uuid', $wave))
            ->when($picker, fn ($where) => $picker === 'none' ? $where->whereNull('assigned_to_uuid') : $where->where('assigned_to_uuid', $picker === 'me' ? session('user') : $picker));
        if ($order = $request->input('order')) {
            $order = Selling::find($order)->uuid;
            $query->where(fn ($where) => $where->where('sales_order_uuid', $order)->orWhereHas('items', fn ($items) => $items->where('sales_order_uuid', $order)));
        }
        if ($search = $request->input('query')) {
            $like = StockControl::like($search);
            $query->where(fn ($where) => $where->where('pick_list_number', 'like', $like)->orWhere('public_id', 'like', $like)->orWhere('tote', 'like', $like)->orWhereIn('wave_uuid', Wave::withOnly([])->where('wave_number', 'like', $like)->orWhere('name', 'like', $like)->select('uuid'))
                ->orWhereIn('sales_order_uuid', SalesOrder::withOnly([])->where('order_number', 'like', $like)->select('uuid'))->orWhereHas('items', fn ($items) => $items->whereIn('sales_order_uuid', SalesOrder::withOnly([])->where('order_number', 'like', $like)->select('uuid'))));
        }

        return $query;
    }

    public function listStats(Request $request)
    {
        return response()->json(collect(['to_pick', 'in_progress', 'short', 'done', 'empty'])->mapWithKeys(fn ($view) => [$view => Picking::only($this->listsOf($request), $view)->count()]));
    }

    public function staff()
    {
        return response()->json(StockControl::staff()->values());
    }

    /** POST picking/lists { orders: [], grouping?, assigned_to_uuid? } */
    public function makeLists(Request $request)
    {
        return StockControl::attempt(fn () => Picking::make((array) $request->input('orders', []), $request->only(['grouping', 'assigned_to_uuid', 'priority'])));
    }

    public function show(string $id)
    {
        return response()->json(Picking::show(Picking::find($id)));
    }

    /** PUT picking/lists/{id} { assigned_to_uuid, tote, station, priority } */
    public function edit(Request $request, string $id)
    {
        return $this->step($id, fn ($list) => Picking::edit($list, $request->only(['assigned_to_uuid', 'tote', 'station', 'priority'])));
    }

    public function start(Request $request, string $id)
    {
        return $this->step($id, fn ($list) => Picking::start($list, $request->only(['tote'])));
    }

    public function pause(string $id)
    {
        return $this->step($id, fn ($list) => Picking::pause($list));
    }

    public function handOver(Request $request, string $id)
    {
        return $this->step($id, fn ($list) => Picking::handOver($list, (string) $request->input('to')));
    }

    public function dropList(string $id)
    {
        return $this->step($id, function ($list) {
            Fulfilment::allow('update pick-list');
            \Illuminate\Support\Facades\DB::transaction(fn () => Picking::drop($list));
        });
    }

    /** POST picking/lists/{id}/scan { stop, code } */
    public function scan(Request $request, string $id)
    {
        return StockControl::attempt(fn () => Picking::scan(Picking::find($id), (string) $request->input('stop'), trim((string) $request->input('code'))));
    }

    /** POST picking/lists/{id}/pick { stop, units } */
    public function pick(Request $request, string $id)
    {
        return $this->step($id, fn ($list) => Picking::pick($list, (string) $request->input('stop'), (int) $request->input('units')));
    }

    public function skip(Request $request, string $id)
    {
        return $this->step($id, fn ($list) => Picking::skip($list, (string) $request->input('stop')));
    }

    /** GET picking/lists/{id}/short?stop&found */
    public function shortPlan(Request $request, string $id)
    {
        return StockControl::attempt(fn () => Picking::shortPlan(Picking::find($id), (string) $request->input('stop'), (int) $request->input('found')));
    }

    /** POST picking/lists/{id}/short { stop, found, reason, then, from, note } */
    public function short(Request $request, string $id)
    {
        return $this->step($id, fn ($list) => Picking::short($list, (string) $request->input('stop'), $request->only(['found', 'reason', 'then', 'from', 'note'])));
    }

    public function complete(string $id)
    {
        return StockControl::attempt(fn () => Picking::summary(Picking::complete(Picking::find($id))->refresh()));
    }

    public function summary(string $id)
    {
        return response()->json(Picking::summary(Picking::find($id)));
    }

    private function step(string $id, callable $do)
    {
        return StockControl::attempt(function () use ($id, $do) {
            $do(Picking::find($id));

            return Picking::show(Picking::find($id));
        });
    }
}
