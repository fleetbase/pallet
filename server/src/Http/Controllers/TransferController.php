<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\FleetOps\Models\Order;
use Fleetbase\FleetOps\Models\OrderConfig;
use Fleetbase\FleetOps\Models\Payload;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\File;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\Inventory;
use Fleetbase\Pallet\Models\Product;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransfer;
use Fleetbase\Pallet\Models\Warehouse;
use Fleetbase\Pallet\Notifications\TransferReceivedShort;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\PutAway;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\Transfers;
use Fleetbase\Pallet\Support\Warehouses;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The transfers list, the transfer document, and every step from a draft to done. */
class TransferController extends Controller
{
    private const TABLE = 'pallet_stock_transfers';

    /* ── The list ─────────────────────────────────────────────────────── */

    /** GET transfers?view&query&warehouse&type&sort&page&limit */
    public function index(Request $request)
    {
        $query = $this->listed($request);
        StockControl::sort($query, $request->input('sort'), ['number' => 'transfer_number', 'type' => 'type', 'shipped_at' => 'shipped_at', 'eta_at' => 'eta_at', 'created_at' => 'created_at', 'units' => 'units', 'lines' => 'lines_count'], '-created_at');

        return StockControl::page($request, $query->orderByDesc('id'), fn ($transfer) => $this->row($transfer));
    }

    private function base(Request $request)
    {
        $query = StockTransfer::query()->where(self::TABLE . '.company_uuid', session('company'));
        if ($warehouse = $request->input('warehouse')) {
            $query->where(fn ($where) => $where->where('from_warehouse_uuid', $warehouse)->orWhere('to_warehouse_uuid', $warehouse));
        }

        return $query;
    }

    private function listed(Request $request)
    {
        $sum   = fn (string $of) => "(select coalesce(sum({$of}), 0) from pallet_stock_transfer_items i where i.stock_transfer_uuid = " . self::TABLE . '.uuid and i.deleted_at is null)';
        $query = $this->base($request)->with(['items', 'fromWarehouse', 'toWarehouse'])->select(self::TABLE . '.*')->selectRaw($sum('i.quantity') . ' as units')->selectRaw($sum('1') . ' as lines_count');
        Transfers::only($query, $request->input('view'));
        $query->when($request->input('type'), fn ($where, $type) => $where->whereIn('type', (array) $type));
        $query->when($request->input('unexplained'), fn ($where) => Transfers::only($where->where(self::TABLE . '.status', 'completed'), 'discrepancy'));
        if ($search = $request->input('query')) {
            $like = StockControl::like($search);
            $query->where(fn ($where) => $where->where('transfer_number', 'like', $like)->orWhere(self::TABLE . '.public_id', 'like', $like)->orWhere('reference', 'like', $like)->orWhere('tracking_number', 'like', $like)
                ->orWhereHas('items.product', fn ($product) => $product->where('name', 'like', $like)->orWhere('sku', 'like', $like)));
        }

        return $query;
    }

    private function row(StockTransfer $transfer): array
    {
        $state    = Transfers::state($transfer);
        $shipped  = $transfer->shipped_at ? (int) $transfer->items->sum(fn ($item) => $item->shipped()) : 0;
        $picked   = $transfer->items->filter(fn ($item) => (int) $item->quantity_picked > 0)->count();

        return [
            'uuid'       => $transfer->uuid, 'public_id' => $transfer->public_id, 'number' => $transfer->transfer_number, 'state' => $state, 'type' => $transfer->type, 'picking' => $state === 'approved' && $picked > 0,
            'from'       => $this->place($transfer->fromWarehouse), 'to' => $this->place($transfer->toWarehouse), 'lines' => $transfer->items->count(), 'units' => (int) $transfer->items->sum('quantity'), 'shipped' => $shipped,
            'received'   => (int) $transfer->items->sum('quantity_received'), 'damaged' => (int) $transfer->items->sum('quantity_damaged'), 'differences' => collect(Transfers::differences($transfer))->sum('quantity'), 'is_old' => Transfers::isOld($transfer),
            'shipped_at' => StockControl::at($transfer->shipped_at), 'eta_at' => StockControl::at($transfer->eta_at), 'late' => $state === 'in_transit' && $transfer->eta_at?->isPast(), 'created_at' => StockControl::at($transfer->created_at), 'carrier' => $transfer->carrier, 'reference' => $transfer->reference,
        ];
    }

    private function place(?Warehouse $warehouse): ?array
    {
        return $warehouse ? ['uuid' => $warehouse->uuid, 'id' => $warehouse->public_id, 'name' => $warehouse->name, 'code' => $warehouse->code] : null;
    }

    /** GET transfers/counts: the tabs, and old transfers that end short with no explanation. */
    public function counts(Request $request)
    {
        $views = ['all' => $this->base($request)->count()];
        foreach (Transfers::STATES as $state) {
            $views[$state] = Transfers::only($this->base($request), $state)->count();
        }
        $old  = Transfers::only($this->base($request)->where(self::TABLE . '.status', 'completed'), 'discrepancy')->orderBy('id')->get();
        $none = $old->filter(fn ($transfer) => (int) $transfer->items->sum('quantity_received') === 0);

        return response()->json(['views' => $views, 'unexplained' => ['count' => $old->count(), 'nothing' => $none->count(), 'units' => (int) $old->sum(fn ($transfer) => $transfer->items->sum(fn ($item) => $item->shipped() - (int) $item->quantity_received)), 'first' => $old->first()?->public_id]]);
    }

    /** GET transfers/export */
    public function export(Request $request)
    {
        $rows = $this->listed($request)->orderByDesc('id')->limit(5000)->get()->map(fn ($transfer) => $this->row($transfer))
            ->map(fn ($row) => [$row['number'], $row['from']['name'] ?? '', $row['to']['name'] ?? '', $row['type'], $row['state'], $row['lines'], $row['units'], $row['shipped'], $row['received'], $row['damaged'], $row['shipped_at'], $row['eta_at'], $row['carrier'], $row['reference'], $row['created_at']]);

        return ProductTimeline::csv(['Transfer', 'From', 'To', 'Type', 'Status', 'Lines', 'Units', 'Shipped', 'Received', 'Damaged', 'Shipped at', 'ETA', 'Carrier', 'Reference', 'Created'], $rows, 'transfers.csv');
    }

    /* ── Writing one ──────────────────────────────────────────────────── */

    private function warehouse(?string $id): ?Warehouse
    {
        return $id ? Warehouse::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first() : null;
    }

    /** POST transfers/preview: the lines as typed, with what is free, what is wrong and what approving would leave. */
    public function preview(Request $request)
    {
        $from = $this->warehouse($request->input('from'));
        if (!$from) {
            return response()->error('Choose the warehouse it leaves from.', 422);
        }

        return response()->json(Transfers::preview(['from' => $from, 'to' => $this->warehouse($request->input('to')), 'type' => $request->input('type', 'standard'), 'lines' => (array) $request->input('lines', [])]));
    }

    /** GET transfers/low?from&to: what the destination is short of and the source has. */
    public function low(Request $request)
    {
        [$from, $to] = [$this->warehouse($request->input('from')), $this->warehouse($request->input('to'))];

        return $from && $to ? response()->json(['lines' => Transfers::lowAt($from, $to)]) : response()->error('Choose both warehouses first.', 422);
    }

    /** POST transfers/read-lines: pasted rows of SKU (or barcode) and quantity, with the ones nobody could match. */
    public function readLines(Request $request)
    {
        $lines   = [];
        $unknown = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $request->input('text')) as $row) {
            $parts = array_values(array_filter(array_map('trim', preg_split('/[\t,;]+/', $row)), 'strlen'));
            if (!$parts) {
                continue;
            }
            $find = fn (string $code) => Product::where('company_uuid', session('company'))->where(fn ($query) => $query->where('sku', $code)->orWhere('barcode', $code)->orWhere('name', $code))->first();
            // "SKU-1 4" typed with a space, unless that is a name as it stands
            if (count($parts) === 1 && !$find($parts[0]) && preg_match('/^(.+?)\s+(\d+)$/', $parts[0], $typed)) {
                $parts = [$typed[1], $typed[2]];
            }
            $product                          = $find($parts[0]);
            $units                            = (int) (count($parts) > 1 ? end($parts) : 1);
            $product && $units > 0 ? $lines[] = ['product_uuid' => $product->uuid, 'quantity' => $units, 'lot_number' => count($parts) > 2 ? $parts[1] : null] : $unknown[] = trim($row);
        }

        return response()->json(['lines' => $lines, 'unknown' => $unknown]);
    }

    /** POST transfers, PUT transfers/{id}: keep a draft, or submit it with `submit`. */
    public function save(Request $request, ?string $id = null)
    {
        $from = $this->warehouse($request->input('from'));
        $to   = $this->warehouse($request->input('to'));
        if (!$from || !$to) {
            return response()->error('Choose where it leaves from and where it goes.', 422);
        }
        if ($from->uuid === $to->uuid) {
            return response()->error('A transfer goes to another warehouse. To change location inside one, move the stock.', 422);
        }
        if ($why = Warehouses::refusal($from, 'transfer')) {
            return response()->error($why, 422);
        }
        $lines = collect((array) $request->input('lines', []))->filter(fn ($line) => !empty($line['product_uuid']))->values()->all();
        $known = Product::where('company_uuid', session('company'))->whereIn('uuid', array_column($lines, 'product_uuid'))->pluck('uuid');
        if (collect($lines)->contains(fn ($line) => !$known->contains($line['product_uuid']) || (int) ($line['quantity'] ?? 0) < 1)) {
            return response()->error('Every line needs a product and a quantity of 1 or more.', 422);
        }

        return StockControl::attempt(fn () => DB::transaction(function () use ($request, $id, $from, $to, $lines) {
            $needed   = $request->input('needed_by_at');
            $transfer = Transfers::save($id ? $this->find($id) : null, ['from' => $from, 'to' => $to, 'type' => $request->input('type'), 'needed_by_at' => $needed ? Carbon::parse($needed) : null, 'reference' => $request->input('reference'), 'notes' => $request->input('notes'), 'lines' => $lines]);
            if ($request->boolean('submit') && $transfer->status === 'draft') {
                $transfer = Transfers::submit($transfer);
            }

            return ['transfer' => $this->row($transfer->refresh())];
        }));
    }

    /* ── The document ─────────────────────────────────────────────────── */

    private function find(string $id): StockTransfer
    {
        return StockTransfer::where('company_uuid', session('company'))->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id)->orWhere('transfer_number', $id))->firstOrFail();
    }

    /** GET transfers/{id} */
    public function show(string $id)
    {
        return response()->json($this->document($this->find($id)));
    }

    private function document(StockTransfer $transfer): array
    {
        $transfer->load(['items.product', 'items.binLocation', 'items.toBinLocation', 'fromWarehouse', 'toWarehouse']);
        $state  = Transfers::state($transfer);
        $meta   = (array) $transfer->meta;
        $before = in_array($transfer->status, ['draft', 'pending']);
        $plan   = $before && $transfer->fromWarehouse ? Transfers::preview(['from' => $transfer->fromWarehouse, 'to' => $transfer->toWarehouse, 'type' => $transfer->type, 'lines' => Transfers::lines($transfer)]) : null;
        $items  = $transfer->items->sortBy('id')->values();
        $open   = Transfers::differences($transfer);
        $person = fn ($uuid) => StockControl::person($uuid);

        return $this->row($transfer) + [
            'notes'        => $transfer->notes, 'needed_by_at' => StockControl::at($transfer->needed_by_at), 'tracking_number' => $transfer->tracking_number, 'submitted_at' => StockControl::at($transfer->submitted_at), 'approved_at' => StockControl::at($transfer->approved_at), 'received_at' => StockControl::at($transfer->received_at), 'closed_at' => StockControl::at($transfer->closed_at), 'updated_at' => StockControl::at($transfer->updated_at),
            'requested_by' => $person($transfer->requested_by_uuid), 'approved_by' => $person($transfer->approved_by_uuid), 'shipped_by' => $person($transfer->shipped_by_uuid), 'received_by' => $person($transfer->received_by_uuid), 'picking_since' => data_get($meta, 'picking.at'), 'picked_by' => $person(data_get($meta, 'picking.by')),
            'packages'     => data_get($meta, 'packages'), 'package_type' => data_get($meta, 'package_type'), 'condition' => data_get($meta, 'condition'), 'receipt' => data_get($meta, 'receipt'), 'photos' => $this->files((array) data_get($meta, 'photos', [])), 'receipt_photos' => $this->files((array) data_get($meta, 'receipt.photos', [])), 'rejected' => data_get($meta, 'rejected') ? data_get($meta, 'rejected') + ['name' => $person(data_get($meta, 'rejected.by'))['name'] ?? null] : null, 'automatic' => (bool) data_get($meta, 'approved_automatically'),
            'written_off'  => (int) data_get($meta, 'written_off', 0), 'results' => (array) data_get($meta, 'results', []), 'resolution' => data_get($meta, 'resolution'), 'resolution_note' => data_get($meta, 'resolution_note'), 'resolved_by' => $person(data_get($meta, 'resolved_by')),
            'order'        => $this->order($transfer), 'can_dispatch' => $transfer->fromWarehouse?->place_uuid && $transfer->toWarehouse?->place_uuid,
            'return_of'    => $transfer->return_of_uuid ? StockTransfer::withOnly([])->where('uuid', $transfer->return_of_uuid)->first(['public_id', 'transfer_number'])?->only(['public_id', 'transfer_number']) : null, 'returns' => StockTransfer::withOnly([])->where('return_of_uuid', $transfer->uuid)->get(['public_id', 'transfer_number', 'status']),
            'points'       => ['from' => $transfer->fromWarehouse ? Warehouses::point($transfer->fromWarehouse) : null, 'to' => $transfer->toWarehouse ? Warehouses::point($transfer->toWarehouse) : null],
            'currency'     => $items->first()?->product?->currency, 'value' => Transfers::worth($transfer), 'approval' => $transfer->fromWarehouse ? Transfers::approval($transfer->fromWarehouse, Transfers::worth($transfer)) : null, 'refusal' => $transfer->status === 'pending' ? Transfers::approvalRefusal($transfer) : null, 'plan' => $plan,
            'holds'        => Transfers::holds($transfer)->get()->map(fn ($hold) => ['quantity' => (int) $hold->quantity, 'item' => data_get($hold->meta, 'transfer_item'), 'number' => $hold->number, 'location' => $hold->inventory?->binLocation?->bin_number, 'on_hand' => (int) $hold->inventory?->quantity]),
            'items'        => $items->map(fn ($item, $index) => [
                'uuid'          => $item->uuid, 'line' => $index + 1, 'product' => $item->product ? StockControl::product($item->product) : null, 'variant_uuid' => $item->variant_uuid, 'inventory_uuid' => $item->inventory_uuid, 'lot' => $item->lot_number ?: collect((array) data_get($item->meta, 'allocations'))->pluck('lot')->filter()->unique()->join(', '),
                'quantity'      => (int) $item->quantity, 'picked' => $item->quantity_picked, 'shipped' => $transfer->shipped_at ? $item->shipped() : null, 'received' => (int) $item->quantity_received, 'damaged' => (int) $item->quantity_damaged, 'outstanding' => in_array($transfer->status, ['in_transit', 'discrepancy']) ? Transfers::outstanding($item) : 0,
                'location'      => $item->binLocation?->bin_number ?? data_get($item->meta, 'allocations.0.location'), 'to' => $item->toBinLocation ? ['uuid' => $item->toBinLocation->uuid, 'name' => $item->toBinLocation->bin_number] : null, 'allocations' => (array) data_get($item->meta, 'allocations', []), 'answers' => (array) data_get($item->meta, 'answers', []), 'linked' => data_get($item->meta, 'linked_adjustment'), 'claim' => data_get($item->meta, 'claim'),
                'on_hand_there' => $transfer->to_warehouse_uuid ? (int) Inventory::where('warehouse_uuid', $transfer->to_warehouse_uuid)->where('product_uuid', $item->product_uuid)->sum('quantity') : 0,
            ]),
            'open'  => array_map(fn ($difference) => $difference + ['likely' => $difference['kind'] === 'old' ? Transfers::likely($transfer, $items->firstWhere('uuid', $difference['item']), $difference['quantity'])->map(fn ($adjustment) => ['uuid' => $adjustment->uuid, 'id' => $adjustment->public_id, 'number' => $adjustment->number ?: $adjustment->public_id, 'quantity' => (int) $adjustment->quantity, 'reason' => $adjustment->reason, 'names_it' => str_contains((string) $adjustment->reason, (string) $transfer->transfer_number), 'by' => $person($adjustment->created_by_uuid)['name'] ?? null, 'at' => StockControl::at($adjustment->created_at)]) : []], $open),
            'trail' => StockControl::trail($transfer->uuid, StockTransfer::class),
        ];
    }

    private function files(array $ids): array
    {
        return $ids ? File::where('company_uuid', session('company'))->whereIn('uuid', $ids)->get()->map(fn ($file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'url' => $file->url])->all() : [];
    }

    private function order(StockTransfer $transfer): ?array
    {
        $order = ($uuid = data_get($transfer->meta, 'order_uuid')) ? Order::withTrashed()->where('uuid', $uuid)->first() : null;

        return $order ? ['id' => $order->public_id, 'status' => $order->status, 'tracking' => $order->trackingNumber?->tracking_number, 'driver' => $order->driverAssigned?->name] : null;
    }

    /** GET transfers/{id}/ledger: both warehouses' movements for this transfer. */
    public function ledger(string $id)
    {
        $transfer = $this->find($id);
        $rows     = DB::table('pallet_stock_transactions as t')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 't.destination_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 't.bin_location_uuid')->leftJoin('pallet_products as p', 'p.uuid', '=', 't.product_uuid')->leftJoin('users as u', 'u.uuid', '=', 't.created_by_uuid')
            ->where('t.company_uuid', session('company'))->whereNull('t.deleted_at')->where(fn ($query) => $query->where('t.meta->transfer_uuid', $transfer->uuid)->orWhere('t.meta->reference_number', $transfer->transfer_number)->orWhere('t.meta->reason', 'like', StockControl::like($transfer->transfer_number)))
            ->orderBy('t.id')->get(['t.public_id as id', 't.transaction_type as type', 't.quantity', 't.balance_after', 't.lot_number as lot', 't.meta', 't.created_at as at', 't.destination_uuid', 'w.name as warehouse', 'b.bin_number as location', 'p.name as product', 'u.name as by'])
            ->map(fn ($row) => ['id' => $row->id, 'type' => $row->type, 'sub' => data_get(json_decode($row->meta ?? 'null', true), 'adjustment_type'), 'reason' => data_get(json_decode($row->meta ?? 'null', true), 'reason'), 'quantity' => (int) $row->quantity, 'balance' => $row->balance_after, 'lot' => $row->lot, 'warehouse' => $row->warehouse, 'side' => $row->destination_uuid === $transfer->from_warehouse_uuid ? 'from' : 'to', 'location' => $row->location, 'product' => $row->product, 'by' => $row->by, 'at' => StockControl::at($row->at)]);
        $off      = StockAdjustment::where('company_uuid', session('company'))->where('meta->transfer_uuid', $transfer->uuid)->where('meta->in_transit', true)->with('product')->get()
            ->map(fn ($lost) => ['id' => $lost->public_id, 'type' => 'transit_loss', 'sub' => null, 'reason' => $lost->reason, 'quantity' => (int) $lost->quantity, 'balance' => null, 'lot' => null, 'warehouse' => null, 'side' => 'transit', 'location' => null, 'product' => $lost->product?->name, 'by' => StockControl::person($lost->created_by_uuid)['name'] ?? null, 'at' => StockControl::at($lost->created_at)]);

        return response()->json(['rows' => $rows->concat($off)->sortBy('at')->values(), 'matches' => $rows->isNotEmpty()]);
    }

    /* ── Steps ────────────────────────────────────────────────────────── */

    private function step(string $id, callable $change)
    {
        return StockControl::attempt(function () use ($id, $change) {
            $transfer = $change($this->find($id)) ?? $this->find($id);

            return $this->document($transfer->refresh());
        });
    }

    public function submit(string $id)
    {
        return $this->step($id, fn ($transfer) => Transfers::submit($transfer));
    }

    public function approve(string $id)
    {
        return $this->step($id, fn ($transfer) => Transfers::approve($transfer));
    }

    public function reject(Request $request, string $id)
    {
        return $this->step($id, fn ($transfer) => Transfers::reject($transfer, $request->input('reason')));
    }

    public function cancel(Request $request, string $id)
    {
        return $this->step($id, function ($transfer) use ($request) {
            if (Transfers::isOld($transfer) || in_array($transfer->status, ['completed', 'discrepancy', 'cancelled'])) {
                throw new \RuntimeException('It already arrived, so it cannot be cancelled.');
            }
            if ((int) $transfer->items->sum('quantity_received') > 0) {
                throw new \RuntimeException('Some of it was received, so it cannot be cancelled. Receive the rest, or say it is lost.');
            }
            $transfer->meta = array_merge((array) $transfer->meta, array_filter(['cancelled_why' => $request->input('reason')]));
            $transfer->save();
            $transfer->cancel($transfer->status === 'in_transit');
        });
    }

    public function pick(Request $request, string $id)
    {
        return $this->step($id, fn ($transfer) => Transfers::pick($transfer, (array) $request->input('lines', [])));
    }

    public function ship(Request $request, string $id)
    {
        return $this->step($id, fn ($transfer) => DB::transaction(function () use ($request, $transfer) {
            if ($why = Warehouses::refusal($transfer->fromWarehouse, 'transfer')) {
                throw new \RuntimeException($why);
            }
            if ($request->has('lines')) {
                Transfers::pick($transfer, (array) $request->input('lines'));
            }
            $eta      = $request->input('eta_at');
            $transfer = Transfers::ship($transfer, ['carrier' => $request->input('carrier'), 'tracking_number' => $request->input('tracking_number'), 'eta_at' => $eta ? Carbon::parse($eta) : null, 'packages' => (int) $request->input('packages') ?: null, 'package_type' => $request->input('package_type')]);
            if ($request->boolean('dispatch')) {
                $this->dispatchOrder($transfer);
            }

            return $transfer;
        }));
    }

    /** An order in Fleet-Ops from one warehouse to the other, so a driver can take it. */
    private function dispatchOrder(StockTransfer $transfer): void
    {
        $from = $transfer->fromWarehouse;
        $to   = $transfer->toWarehouse;
        if (!$from->place_uuid || !$to->place_uuid) {
            throw new \RuntimeException('Both warehouses need an address before a driver can be sent.');
        }
        $payload = Payload::create(['company_uuid' => $transfer->company_uuid, 'pickup_uuid' => $from->place_uuid, 'dropoff_uuid' => $to->place_uuid, 'type' => 'transport']);
        foreach ($transfer->items as $item) {
            $payload->entities()->create(['company_uuid' => $transfer->company_uuid, 'payload_uuid' => $payload->uuid, 'name' => $item->product?->name, 'sku' => $item->product?->sku, 'type' => 'product', 'description' => $item->shipped() . ' × ' . $item->product?->name, 'meta' => ['quantity' => $item->shipped(), 'transfer_item' => $item->uuid]]);
        }
        $config         = OrderConfig::defaultOrCreate();
        $order          = Order::create(['company_uuid' => $transfer->company_uuid, 'created_by_uuid' => session('user'), 'payload_uuid' => $payload->uuid, 'order_config_uuid' => $config?->uuid, 'type' => $config?->key ?? 'transport', 'status' => 'created', 'internal_id' => $transfer->transfer_number, 'scheduled_at' => null, 'notes' => $transfer->notes, 'meta' => ['pallet_transfer' => $transfer->public_id]]);
        $transfer->meta = array_merge((array) $transfer->meta, ['order_uuid' => $order->uuid]);
        $transfer->save();
        $transfer->logAuditEvent(AuditEventType::STOCK_TRANSFER, 'Delivery Order Created', 'dispatched', null, ['order' => $order->public_id]);
    }

    /** GET transfers/{id}/receiving: where each line should go at the destination. */
    public function receiving(string $id)
    {
        $transfer = $this->find($id);

        return response()->json(['lines' => $transfer->items->mapWithKeys(function ($item) use ($transfer) {
            $units = Transfers::outstanding($item);
            $there = $units && $item->product && $transfer->toWarehouse ? PutAway::suggest($transfer->toWarehouse, $item->product, $units)['location'] : null;

            return [$item->uuid => $there];
        }), 'damaged' => StockControl::bin(Warehouses::defaultLocation($transfer->toWarehouse, 'damaged') ?? Warehouses::defaultLocation($transfer->toWarehouse, 'quarantine')), 'refusal' => Warehouses::refusal($transfer->toWarehouse, 'receive')]);
    }

    public function receive(Request $request, string $id)
    {
        $receipt = ['lines' => (array) $request->input('lines', []), 'condition' => $request->input('condition'), 'photos' => array_values(array_filter((array) $request->input('photos', [])))];

        return $this->step($id, function ($transfer) use ($request, $receipt) {
            if ($request->boolean('keep')) {
                return Transfers::saveReceipt($transfer, $receipt);
            }
            $transfer = Transfers::receive($transfer, $receipt);
            $person   = $transfer->requestedBy;
            if ($transfer->status === 'discrepancy' && $person && $person->uuid !== session('user')) {
                try {
                    $person->notify(new TransferReceivedShort($transfer));
                } catch (\Throwable $failed) {
                    report($failed);
                }
            }

            return $transfer;
        });
    }

    /** POST transfers/{id}/resolve: with `dry_run`, what the answers would write. */
    public function resolve(Request $request, string $id)
    {
        $answers = collect((array) $request->input('answers', []))->map(fn ($answer) => is_array($answer) ? $answer : ['answer' => $answer])->all();
        if (!$request->boolean('dry_run')) {
            return $this->step($id, fn ($transfer) => Transfers::resolve($transfer, $answers, $request->input('note')));
        }
        $transfer = $this->find($id);
        $writes   = Transfers::writes($transfer, $answers);
        $open     = Transfers::differences($transfer);
        $left     = collect($writes)->where('answer', 'open')->sum('units');

        return response()->json([
            'writes'   => array_map(fn ($write) => ['key' => $write['difference']['key'], 'kind' => $write['difference']['kind']] + array_intersect_key($write, array_flip(['answer', 'product', 'lot', 'units', 'change', 'value', 'balance', 'warehouse', 'where', 'reason'])), $writes),
            'complete' => count($writes) === count($open), 'refusal' => Transfers::settleRefusal($transfer, $writes), 'value' => array_sum(array_column($writes, 'value')),
            'after'    => ['in_transit' => (int) $left, 'state' => count($writes) === count($open) && !$left ? 'completed' : 'discrepancy', 'units' => count($writes)],
        ]);
    }
}
