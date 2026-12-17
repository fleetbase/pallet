<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\User;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Models\BinLocation;
use Fleetbase\Pallet\Models\CycleCount;
use Fleetbase\Pallet\Models\CycleCountItem;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\PickList;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Models\WarehouseMember;
use Fleetbase\Pallet\Notifications\CountAssigned;
use Fleetbase\Pallet\Support\CountPlans;
use Fleetbase\Pallet\Support\Counts;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** The counts list and programme, planning and assigning, counting itself, review, and the variance report. */
class CountController extends Controller
{
    private const TABLE = 'pallet_cycle_counts';

    /* ── The list ─────────────────────────────────────────────────────── */

    /** GET counts?view&query&warehouse&sort&page&limit */
    public function index(Request $request)
    {
        $query = $this->listed($request);
        StockControl::sort($query, $request->input('sort'), ['number' => 'count_number', 'scheduled_at' => 'scheduled_at', 'created_at' => 'created_at', 'type' => 'type'], '-created_at');

        return StockControl::page($request, $query->orderByDesc('id'), fn ($count) => $this->row($count));
    }

    private function base(Request $request)
    {
        return CycleCount::query()->where(self::TABLE . '.company_uuid', session('company'))->when($request->input('warehouse'), fn ($query, $warehouse) => $query->where('warehouse_uuid', $warehouse));
    }

    private function listed(Request $request)
    {
        $query = Counts::only($this->base($request), $request->input('view'));
        $query->when($request->input('type'), fn ($where, $type) => $where->whereIn('type', (array) $type));
        if ($search = $request->input('query')) {
            $like = StockControl::like($search);
            $query->where(fn ($where) => $where->where('count_number', 'like', $like)->orWhere('public_id', 'like', $like)->orWhere('notes', 'like', $like)->orWhereHas('warehouse', fn ($warehouse) => $warehouse->where('name', 'like', $like)));
        }

        return $query;
    }

    private function row(CycleCount $count): array
    {
        $items  = $count->items;
        $state  = Counts::state($count);
        $lines  = $items->count();
        $people = $items->pluck('assigned_to_uuid')->push($count->assigned_to_uuid)->filter()->unique();
        $over   = in_array($state, ['review', 'posted', 'rejected']);
        $off    = $over ? $items->filter(fn ($item) => Counts::variance($item) !== 0) : collect();

        return [
            'uuid'  => $count->uuid, 'public_id' => $count->public_id, 'number' => $count->count_number, 'state' => $state, 'stage' => $count->stage, 'type' => $count->type, 'warehouse' => $count->warehouse ? ['uuid' => $count->warehouse->uuid, 'id' => $count->warehouse->public_id, 'name' => $count->warehouse->name] : null,
            'scope' => CountPlans::scopeOf($count), 'scheduled_at' => StockControl::at($count->scheduled_at), 'due_at' => StockControl::at($count->due_at), 'created_at' => StockControl::at($count->created_at), 'counter' => StockControl::person($people->first())['name'] ?? null, 'others' => max(0, $people->count() - 1),
            'lines' => $lines, 'counted' => $items->where('status', 'counted')->count(), 'accuracy' => $over && $lines ? round(($lines - $off->count()) / $lines * 100, 1) : null, 'net' => $state === 'posted' ? (int) $off->sum(fn ($item) => Counts::variance($item)) : null, 'variances' => $off->count(), 'is_planned' => $count->rules !== null,
        ];
    }

    public function counts(Request $request)
    {
        return response()->json(['views' => ['all' => $this->base($request)->count()] + collect(['planned', 'counting', 'review', 'posted', 'rejected'])->mapWithKeys(fn ($view) => [$view => Counts::only($this->base($request), $view)->count()])->all()]);
    }

    public function export(Request $request)
    {
        $rows = $this->listed($request)->orderByDesc('id')->limit(5000)->get()->map(fn ($count) => $this->row($count))->map(fn ($row) => [$row['number'], $row['warehouse']['name'] ?? '', $row['scope']['kind'] . ($row['scope']['names'] ? ': ' . implode(', ', $row['scope']['names']) : ''), $row['type'], $row['scheduled_at'], $row['counter'], $row['lines'], $row['accuracy'], $row['state'], $row['net']]);

        return ProductTimeline::csv(['Count', 'Warehouse', 'Scope', 'Type', 'Scheduled', 'Counter', 'Lines', 'Accuracy %', 'Status', 'Net units'], $rows, 'cycle-counts.csv');
    }

    /* ── The programme ────────────────────────────────────────────────── */

    public function programme()
    {
        return response()->json(CountPlans::overview());
    }

    public function saveProgramme(Request $request)
    {
        if ($why = Access::refusal('update setting')) {
            return response()->error($why, 403);
        }
        $classes = array_map('intval', array_intersect_key((array) $request->input('classes', []), array_flip(CountPlans::CLASSES)));
        if (collect($classes)->contains(fn ($days) => $days < 1 || $days > 1095)) {
            return response()->error('Count each class every 1 to 1,095 days.', 422);
        }
        PalletSettings::save(['counts' => ['programme' => ['on' => $request->boolean('on'), 'classes' => $classes, 'lead_days' => min(30, max(0, (int) $request->input('lead_days', 2))), 'warehouses' => (array) $request->input('warehouses', []), 'blind' => $request->boolean('blind', true), 'freeze' => $request->boolean('freeze', true)]]]);

        return response()->json(CountPlans::overview());
    }

    /* ── Planning ─────────────────────────────────────────────────────── */

    private function warehouse(?string $id): ?Warehouse
    {
        return $id ? Warehouse::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first() : null;
    }

    /** POST counts/preview: the lines a scope and rules give. Expected figures are never sent for a blind count. */
    public function preview(Request $request)
    {
        $warehouse = $this->warehouse($request->input('warehouse'));
        if (!$warehouse) {
            return response()->error('Choose a warehouse.', 422);
        }
        $rules = CountPlans::rules((array) $request->input('rules', []));
        $lines = CountPlans::lines($warehouse, (array) $request->input('scope', []), $rules);
        $bins  = $lines->pluck('bin')->filter()->unique('uuid');

        return response()->json([
            'total' => $lines->count(), 'minutes' => CountPlans::minutes($lines), 'locations' => $bins->count(), 'products' => $lines->map(fn ($line) => $line['product']?->uuid)->filter()->unique()->count(), 'tasks' => $lines->pluck('task')->unique()->values(),
            'units' => $rules['blind'] ? null : (int) $lines->sum('expected'), 'picking' => $rules['freeze'] ? CountPlans::picking($bins->pluck('uuid')->all(), $lines->pluck('inventory_uuid')->filter()->all()) : [],
            'lines' => $lines->take(60)->map(fn ($line) => ['location' => $line['bin']?->bin_number, 'product' => $line['product']?->name, 'lot' => $line['lot'], 'expected' => $rules['blind'] ? null : $line['expected']])->values(),
        ]);
    }

    /** GET counts/scopes?warehouse: zones, classes and how much the other scopes hold. */
    public function scopes(Request $request)
    {
        $warehouse = $this->warehouse($request->input('warehouse'));
        if (!$warehouse) {
            return response()->error('Choose a warehouse.', 422);
        }
        $rules   = CountPlans::rules(['include_empty' => false]);
        $classes = CountPlans::classes($warehouse)->countBy(fn ($class) => $class);

        return response()->json([
            'zones'    => $warehouse->zones()->get()->map(fn ($zone) => ['uuid' => $zone->uuid, 'name' => $zone->name, 'code' => $zone->code, 'locations' => BinLocation::where('zone_uuid', $zone->uuid)->whereNull('retired_at')->count()])->values(),
            'classes'  => collect(CountPlans::CLASSES)->map(fn ($class) => ['class' => $class, 'products' => $classes[$class] ?? 0]),
            'variance' => CountPlans::lines($warehouse, ['kind' => 'variance'], $rules)->count(), 'rules' => CountPlans::rules(),
        ]);
    }

    /** POST counts */
    public function store(Request $request)
    {
        $warehouse = $this->warehouse($request->input('warehouse'));
        if (!$warehouse) {
            return response()->error('Choose a warehouse.', 422);
        }
        if ($why = Warehouses::refusal($warehouse, 'count')) {
            return response()->error($why, 422);
        }
        $scope = array_intersect_key((array) $request->input('scope', []), array_flip(['kind', 'zones', 'classes', 'locations', 'products', 'days']));
        if (!in_array($scope['kind'] ?? null, CountPlans::KINDS)) {
            return response()->error('Choose what to count.', 422);
        }
        $named = ['zone' => 'zones', 'class' => 'classes', 'locations' => 'locations', 'products' => 'products'][$scope['kind']] ?? null;
        if ($named && empty($scope[$named])) {
            return response()->error('Choose what to count.', 422);
        }
        $at = fn (string $key) => $request->input($key) ? Carbon::parse($request->input($key)) : null;

        return StockControl::attempt(fn () => ['count' => $this->row(Counts::plan($warehouse, $scope, (array) $request->input('rules', []), ['scheduled_at' => $at('scheduled_at'), 'due_at' => $at('due_at'), 'repeat' => (int) $request->input('repeat') ?: null, 'notes' => $request->input('notes'), 'assigned_to_uuid' => $request->input('assigned_to_uuid')]))]);
    }

    /* ── The document ─────────────────────────────────────────────────── */

    public function show(string $id)
    {
        return response()->json($this->document(Counts::find($id)));
    }

    private function document(CycleCount $count): array
    {
        $state  = Counts::state($count);
        $items  = $count->items->sortBy(fn ($item) => [$item->sequence ?? PHP_INT_MAX, $item->id])->values();
        $open   = in_array($state, ['planned', 'assigned', 'counting', 'recount']);
        $hidden = $open && Counts::isBlind($count);
        $rules  = CountPlans::rules((array) $count->rules);
        $name   = fn (?string $uuid) => StockControl::person($uuid);
        $meta   = (array) $count->meta;
        $worth  = fn ($item) => ($cost = StockControl::cost($item->inventory, $item->product)) === null ? null : round($cost * Counts::variance($item));
        $review = in_array($state, ['review', 'posted', 'rejected']);
        $lines  = $items->map(function ($item) use ($hidden, $review, $name, $worth, $state) {
            $tries = (array) data_get($item->meta, 'recounts', []);

            return [
                'uuid'     => $item->uuid, 'location' => $item->binLocation?->bin_number, 'bin_uuid' => $item->bin_location_uuid, 'product' => $item->product ? StockControl::product($item->product) : null, 'variant' => $item->variant?->name, 'lot' => $item->lot_number, 'task' => $item->task, 'status' => $item->status,
                'is_empty' => !$item->product_uuid, 'is_found' => $item->is_found, 'is_over' => $item->is_over, 'count' => $item->status === 'counted' && !($hidden && $item->recount_by_uuid === session('user')) ? (int) $item->counted_quantity : null, 'expected' => $hidden ? null : (int) $item->expected_quantity, 'counted_by' => $name($item->counted_by_uuid), 'counted_at' => StockControl::at($item->counted_at), 'assigned_to' => $name($item->assigned_to_uuid),
                'recount'  => $tries || $item->recounted_at ? $item->recount_quantity : null, 'recounts' => count($tries), 'recount_by' => $name($item->recount_by_uuid), 'recounted_at' => StockControl::at($item->recounted_at),
                'final'    => $review ? Counts::final($item) : null, 'variance' => $review ? Counts::variance($item) : null, 'value' => $review ? $worth($item) : null, 'decision' => $item->decision, 'adjustment_uuid' => $item->stock_adjustment_uuid, 'state' => $state,
            ];
        });
        $off    = $lines->filter(fn ($line) => $line['variance']);
        $writes = $state === 'review' ? Counts::writes($count) : collect();

        return $this->row($count) + [
            'rules'     => $rules, 'is_blind' => Counts::isBlind($count), 'notes' => $count->notes, 'planned_by' => $name($count->created_by_uuid), 'approved_by' => $name($count->approved_by_uuid), 'started_at' => StockControl::at($count->started_at), 'completed_at' => StockControl::at($count->completed_at), 'posted_at' => StockControl::at($count->posted_at ?? ($state === 'posted' ? $count->updated_at : null)), 'updated_at' => StockControl::at($count->updated_at),
            'repeat'    => data_get($meta, 'repeat'), 'source' => data_get($count->scope, 'source'), 'class' => data_get($count->scope, 'class'), 'rejected' => data_get($meta, 'rejected') ? data_get($meta, 'rejected') + ['name' => $name(data_get($meta, 'rejected.by'))['name'] ?? null] : null,
            'reveals'   => collect((array) data_get($meta, 'reveals', []))->map(fn ($reveal) => ['name' => $name($reveal['by'])['name'] ?? null] + $reveal)->values(), 'frozen' => BinLocation::whereIn('uuid', (array) data_get($meta, 'frozen', []))->orderBy('bin_number')->pluck('bin_number'),
            'tasks'     => $items->groupBy(fn ($item) => $item->task ?? '')->map(fn ($set, $task) => ['task' => $task, 'assigned_to' => $name($set->first()->assigned_to_uuid ?? $count->assigned_to_uuid), 'lines' => $set->count(), 'counted' => $set->where('status', 'counted')->count(), 'locations' => $set->pluck('bin_location_uuid')->filter()->unique()->count(), 'units' => $hidden ? null : (int) $set->sum('expected_quantity'), 'minutes' => CountPlans::minutes($set)])->values(),
            'locations' => $items->pluck('bin_location_uuid')->filter()->unique()->count(), 'minutes' => CountPlans::minutes($items), 'items' => $lines, 'currency' => $items->map(fn ($item) => $item->product?->currency)->filter()->first(),
            'figures'   => $review ? ['lines' => $lines->count(), 'matched' => $lines->count() - $off->count(), 'net' => $off->contains(fn ($line) => $line['value'] === null) && $off->whereNotNull('value')->isEmpty() ? null : $off->sum('value'), 'absolute' => $off->sum(fn ($line) => abs((float) $line['value'])), 'units' => $off->sum('variance'), 'off' => Counts::off($count)] : null,
            'writes'    => $writes->map(fn ($write) => ['item' => $write['item']->uuid, 'product' => $write['item']->product?->name, 'location' => $write['item']->binLocation?->bin_number, 'lot' => $write['item']->lot_number, 'change' => $write['change'], 'after' => $write['after'], 'new_row' => !$write['row'], 'moved' => $write['moved'], 'reserved' => (int) ($write['row']?->reserved_quantity ?? 0)])->values(),
            'refusal'   => $state === 'review' ? Counts::approvalRefusal($count) : null, 'mine' => $items->contains(fn ($item) => in_array(session('user'), [$item->assigned_to_uuid, $item->recount_by_uuid])), 'trail' => StockControl::trail($count->uuid, CycleCount::class),
        ];
    }

    /** GET counts/{id}/people: who could count it, what they have on, and their role there. */
    public function people(string $id)
    {
        $count = Counts::find($id);
        $roles = WarehouseMember::where('warehouse_uuid', $count->warehouse_uuid)->pluck('role', 'user_uuid');
        $open  = CycleCount::withOnly([])->where('company_uuid', session('company'))->whereIn('status', ['pending', 'in_progress'])->get(['uuid', 'count_number', 'scheduled_at'])->keyBy('uuid');
        $tasks = CycleCountItem::withOnly([])->whereIn('cycle_count_uuid', $open->keys())->whereNotNull('assigned_to_uuid')->where('status', 'pending')->get(['cycle_count_uuid', 'assigned_to_uuid', 'task'])->groupBy('assigned_to_uuid');
        $picks = PickList::withOnly([])->where('company_uuid', session('company'))->whereNotNull('assigned_to_uuid')->whereIn('status', Warehouses::OPEN_PICKING)->get(['pick_list_number', 'assigned_to_uuid'])->groupBy('assigned_to_uuid');

        return response()->json(StockControl::staff()->map(function ($person) use ($count, $roles, $tasks, $picks, $open) {
            $all  = $tasks->get($person->uuid, collect());
            $mine = $all->where('cycle_count_uuid', $count->uuid);

            return ['uuid' => $person->uuid, 'name' => $person->name, 'role' => $count->warehouse?->manager_uuid === $person->uuid ? 'manager' : ($roles[$person->uuid] ?? null), 'tasks' => $mine->pluck('task')->unique()->values(), 'lines' => $mine->count(), 'load' => $all->count(), 'others' => $all->where('cycle_count_uuid', '!=', $count->uuid)->pluck('cycle_count_uuid')->unique()->map(fn ($uuid) => $open[$uuid]->count_number)->values(), 'picks' => $picks->get($person->uuid, collect())->pluck('pick_list_number')->values()];
        })->values());
    }

    /* ── Steps ────────────────────────────────────────────────────────── */

    private function step(string $id, callable $change)
    {
        return StockControl::attempt(fn () => $this->document($change(Counts::find($id))));
    }

    public function assign(Request $request, string $id)
    {
        return $this->step($id, function ($count) use ($request) {
            $was   = $count->items->pluck('assigned_to_uuid')->filter()->unique();
            $count = Counts::assign($count, (array) $request->input('people', []));
            $count->items->pluck('assigned_to_uuid')->filter()->unique()->diff($was)->reject(fn ($uuid) => $uuid === session('user'))->each(function ($uuid) use ($count) {
                try {
                    User::where('uuid', $uuid)->first()?->notify(new CountAssigned($count));
                } catch (\Throwable $failed) {
                    report($failed);
                }
            });

            return $count;
        });
    }

    public function start(string $id)
    {
        return StockControl::attempt(fn () => $this->screen(Counts::start(Counts::find($id))));
    }

    /** GET counts/{id}/screen: the count screen, location by location, with nothing on it that a blind counter should not see. */
    public function countScreen(string $id)
    {
        return response()->json($this->screen(Counts::find($id)));
    }

    private function screen(CycleCount $count): array
    {
        $work  = $count->status === 'in_progress' && $count->stage !== 'recount_pending' ? Counts::work($count) : collect();
        $mine  = $work->filter(fn ($item) => ($count->stage === 'recount' ? $item->recount_by_uuid : $item->assigned_to_uuid) === session('user'));
        // the rest stays in view once their own part is done
        $isMine = $mine->contains(fn ($item) => !Counts::isDone($count, $item));
        $shown  = $isMine ? $mine : $work;

        return [
            'uuid'       => $count->uuid, 'public_id' => $count->public_id, 'number' => $count->count_number, 'state' => Counts::state($count), 'stage' => $count->stage, 'is_blind' => Counts::isBlind($count), 'due_at' => StockControl::at($count->due_at), 'warehouse' => ['uuid' => $count->warehouse_uuid, 'name' => $count->warehouse?->name],
            'is_recount' => $count->stage === 'recount', 'only_mine' => $isMine, 'lots' => (bool) CountPlans::rules((array) $count->rules)['lots'], 'tasks' => $shown->pluck('task')->filter()->unique()->values(),
            'locations'  => $shown->groupBy(fn ($item) => $item->bin_location_uuid ?? '')->map(function ($set, $bin) use ($count) {
                $sees = Counts::sees($count, $bin ?: null);

                return [
                    'uuid'  => $bin ?: null, 'name' => $set->first()->binLocation?->bin_number, 'barcode' => $set->first()->binLocation?->barcode, 'task' => $set->first()->task, 'done' => $set->every(fn ($item) => Counts::isDone($count, $item)), 'sees' => $sees,
                    'items' => $set->filter(fn ($item) => $item->product_uuid)->values()->map(fn ($item) => ['uuid' => $item->uuid, 'product' => StockControl::product($item->product), 'variant' => $item->variant?->name, 'variant_uuid' => $item->variant_uuid, 'variant_barcode' => $item->variant?->barcode, 'lot' => $item->lot_number, 'count' => Counts::isDone($count, $item) ? ($count->stage === 'recount' ? $item->recount_quantity : $item->counted_quantity) : null, 'expected' => $sees ? (int) $item->expected_quantity : null]),
                ];
            })->values(),
        ];
    }

    /** POST counts/{id}/record {location, lines}: one location's figures. */
    public function record(Request $request, string $id)
    {
        return StockControl::attempt(fn () => $this->screen(Counts::record(Counts::find($id), $request->input('location'), (array) $request->input('lines', []))));
    }

    public function skip(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $count = Counts::find($id);
            Counts::skip($count, $request->input('location'));

            return $this->screen($count->refresh());
        });
    }

    public function reveal(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $count = Counts::find($id);
            Counts::reveal($count, $request->input('location'), (string) $request->input('reason'));

            return $this->screen($count->refresh());
        });
    }

    public function recount(Request $request, string $id)
    {
        return $this->step($id, fn ($count) => Counts::recount($count, (array) $request->input('people', [])));
    }

    public function skipRecount(string $id)
    {
        return $this->step($id, fn ($count) => Counts::skipRecount($count));
    }

    public function post(Request $request, string $id)
    {
        return $this->step($id, function ($count) use ($request) {
            if (!$count->rules) {
                // started from the old screen: it has no lines that can be left out
                $count->approve();

                return $count->refresh();
            }

            return Counts::post($count, (array) $request->input('leave', []));
        });
    }

    public function reject(Request $request, string $id)
    {
        return $this->step($id, fn ($count) => Counts::reject($count, $request->input('reason')));
    }

    /* ── The variance report ──────────────────────────────────────────── */

    /** GET counts/variance?from&to&warehouse&by=line|value */
    public function variance(Request $request)
    {
        [$from, $to, $items] = $this->posted($request);
        $byValue             = $request->input('by') === 'value';
        $rate                = function ($set) use ($byValue) {
            if (!$byValue) {
                return $set->count() ? round($set->filter(fn ($line) => $line['variance'] === 0)->count() / $set->count() * 100, 1) : null;
            }
            $worth = $set->sum('worth');

            return $worth > 0 ? max(0, round((1 - $set->sum(fn ($line) => abs($line['value'])) / $worth) * 100, 1)) : null;
        };
        $off     = $items->filter(fn ($line) => $line['variance'] !== 0);
        $overdue = CountPlans::warehouses()->when($request->input('warehouse'), fn ($set, $uuid) => $set->where('uuid', $uuid))->flatMap(fn ($warehouse) => CountPlans::dates($warehouse))->where('class', 'A');
        $zones   = Inventory::whereNotNull('zone_uuid')->where('company_uuid', session('company'))->where('quantity', '>', 0)->whereIn('product_uuid', $overdue->pluck('product'))->get(['product_uuid', 'zone_uuid'])->groupBy('zone_uuid');

        return response()->json([
            'from'   => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'currency' => $items->pluck('currency')->filter()->first(), 'target' => 97,
            'counts' => $items->pluck('count_uuid')->unique()->count(), 'lines' => $items->count(), 'accuracy' => $rate($items), 'net' => $items->sum('value'), 'absolute' => $items->sum(fn ($line) => abs($line['value'])), 'recount_rate' => $items->count() ? round($items->where('recounted', true)->count() / $items->count() * 100) : null, 'unpriced' => $off->where('priced', false)->count(),
            'weeks'  => $items->groupBy(fn ($line) => Carbon::parse($line['at'])->startOfWeek()->toDateString())->sortKeys()->map(fn ($set, $week) => ['week' => $week, 'accuracy' => $rate($set), 'lines' => $set->count()])->values(),
            'zones'  => $items->groupBy('zone_uuid')->map(function ($set, $zone) use ($rate, $zones, $overdue) {
                $here = $overdue->whereIn('product', $zones->get($zone, collect())->pluck('product_uuid'));

                return ['zone' => $set->first()['zone'], 'warehouse' => $set->first()['warehouse'], 'lines' => $set->count(), 'accuracy' => $rate($set), 'absolute' => $set->sum(fn ($line) => abs($line['value'])), 'class_a' => ['products' => $here->count(), 'overdue' => $here->filter(fn ($row) => $row['due']->isPast())->count(), 'due' => $here->filter(fn ($row) => $row['due']->isFuture() && $row['due']->lte(now()->addDays(14)))->count()]];
            })->values(),
            'largest' => $off->sortByDesc(fn ($line) => $byValue ? abs($line['value']) : abs($line['variance']))->take($request->boolean('all') ? 500 : 10)->values(), 'variances' => $off->count(),
        ]);
    }

    public function exportVariance(Request $request)
    {
        [, , $items] = $this->posted($request);

        return ProductTimeline::csv(['Count', 'Posted', 'Warehouse', 'Zone', 'Location', 'Product', 'SKU', 'Lot', 'Expected', 'Final', 'Variance', 'Value', 'Counter'], $items->map(fn ($line) => [$line['count'], $line['at'], $line['warehouse'], $line['zone'], $line['location'], $line['product'], $line['sku'], $line['lot'], $line['expected'], $line['final'], $line['variance'], $line['value'] / 100, $line['counter']]), 'count-variance.csv');
    }

    /** Lines of the counts posted in a period. @return array{0: Carbon, 1: Carbon, 2: Collection} */
    private function posted(Request $request): array
    {
        $from  = $request->input('from') ? Carbon::parse($request->input('from')) : now()->startOfQuarter();
        $to    = $request->input('to') ? Carbon::parse($request->input('to')) : now()->endOfQuarter();
        $items = $this->base($request)->where('status', 'approved')->whereRaw('coalesce(posted_at, completed_at, updated_at) between ? and ?', [$from, $to])->get()->flatMap(fn ($count) => $count->items->filter(fn ($item) => $item->status === 'counted')->map(function ($item) use ($count) {
            $cost = StockControl::cost($item->inventory, $item->product);

            return [
                'count'     => $count->count_number, 'count_id' => $count->public_id, 'count_uuid' => $count->uuid, 'at' => StockControl::at($count->posted_at ?? $count->completed_at ?? $count->updated_at), 'warehouse' => $count->warehouse?->name, 'location' => $item->binLocation?->bin_number, 'zone_uuid' => $item->binLocation?->zone_uuid ?? '', 'zone' => $item->binLocation?->zone?->code ?: $item->binLocation?->zone?->name,
                'product'   => $item->product?->name, 'product_id' => $item->product?->public_id, 'sku' => $item->product?->sku, 'lot' => $item->lot_number, 'expected' => (int) $item->expected_quantity, 'final' => Counts::final($item), 'variance' => Counts::variance($item), 'value' => round((float) $cost * Counts::variance($item)), 'worth' => (float) $cost * (int) $item->expected_quantity, 'priced' => $cost !== null,
                'recounted' => (bool) $item->recounted_at, 'counter' => StockControl::person($item->counted_by_uuid)['name'] ?? null, 'currency' => $item->product?->currency,
            ];
        }))->values();

        return [$from, $to, $items];
    }
}
