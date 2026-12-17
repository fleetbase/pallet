<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\Comment;
use Fleetbase\Models\File;
use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\StockAdjustment;
use Fleetbase\Pallet\Models\StockTransaction;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\ProductTimeline;
use Fleetbase\Pallet\Support\StockAdjustments;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The adjustments list and one adjustment as its sheet shows it. Asking, deciding and reversing are in StockAdjustmentController. */
class AdjustmentRegisterController extends Controller
{
    private const REVERSED = "exists (select 1 from pallet_stock_adjustment r where r.reversal_of_uuid = a.uuid and r.deleted_at is null and coalesce(r.status, 'posted') = 'posted')";

    /** GET stock-adjustments/table?view=&query=&warehouse=&from=&to=&sort=&page=&limit= */
    public function index(Request $request)
    {
        $page  = max(1, (int) $request->input('page', 1));
        $limit = min(200, max(1, (int) $request->input('limit', 50)));
        $found = $this->found($request);
        $total = (clone $found)->count();

        return response()->json(['data' => $this->rows($found->offset(($page - 1) * $limit)->limit($limit)), 'meta' => ['total' => $total, 'current_page' => $page, 'per_page' => $limit, 'last_page' => max(1, (int) ceil($total / $limit)), 'from' => $total ? ($page - 1) * $limit + 1 : 0, 'to' => min($total, $page * $limit)]]);
    }

    /** GET stock-adjustments/table/counts */
    public function counts(Request $request)
    {
        $row = $this->found($request, false)->reorder()->selectRaw("count(*) as everything, sum(case when a.status = 'pending' then 1 else 0 end) as pending, sum(case when a.status = 'rejected' then 1 else 0 end) as rejected, sum(case when " . self::REVERSED . ' then 1 else 0 end) as reversed')->first();

        return response()->json(['all' => (int) $row->everything, 'pending' => (int) $row->pending, 'posted' => (int) $row->everything - (int) $row->pending - (int) $row->rejected - (int) $row->reversed, 'rejected' => (int) $row->rejected, 'reversed' => (int) $row->reversed]);
    }

    /** GET stock-adjustments/table/export */
    public function export(Request $request)
    {
        return ProductTimeline::csv(['Number', 'When', 'Product', 'SKU', 'Warehouse', 'Location', 'Lot', 'Reason', 'Reference', 'Before', 'Change', 'After', 'Value', 'Currency', 'By', 'Status', 'Note'], $this->rows($this->found($request))->map(fn ($row) => [$row['number'], $row['at'], $row['product'], $row['sku'], $row['warehouse'], $row['location'], $row['lot'], $row['reason'], $row['reference'], $row['before'], $row['change'], $row['after'], $row['value'] === null ? null : round($row['value'] / 100, 2), $row['currency'], $row['by'], $row['state'], $row['note']]), 'adjustments.csv');
    }

    /** GET stock-adjustments/{id}/document */
    public function show(string $id)
    {
        $record = $this->record($id);
        $row    = $this->rows($this->base()->where('a.uuid', $record->uuid))->first();
        $hold   = $record->status === 'pending' ? StockAdjustments::held($record) : null;
        $people = fn ($uuid) => $uuid ? DB::table('users')->where('uuid', $uuid)->value('name') : null;
        $now    = $record->inventory()->first();
        $link   = fn ($one) => $one ? ['id' => $one->public_id, 'number' => $one->number, 'status' => $one->status ?? 'posted'] : null;

        return response()->json(['adjustment' => $row + [
            'name'             => $record->number ?: $record->public_id,
            'type'             => $record->type,
            'rule'             => data_get($record->meta, 'approval_reason') ?: ($record->status === 'pending' ? StockAdjustments::approval((int) $record->quantity, (float) $row['value'], $record->warehouse_uuid)['reason'] : null),
            'ask_note'         => data_get($record->meta, 'approval_note'),
            'rejected_because' => data_get($record->meta, 'rejected_because'),
            'disposal'         => $record->disposal,
            'now'              => $now ? ['on_hand' => (int) $now->quantity, 'reserved' => (int) $now->reserved_quantity, 'available' => (int) $now->available_quantity] : ['on_hand' => 0, 'reserved' => 0, 'available' => 0],
            'is_changed'       => $now && $record->status === 'pending' && (int) $now->quantity !== (int) $record->before_quantity,
            'after_now'        => $record->status === 'pending' ? StockAdjustments::after($record->type ?? 'add', (int) $now?->quantity, (int) data_get($record->meta, 'requested', abs((int) $record->quantity))) : null,
            'held'             => $hold ? ['id' => $hold->public_id, 'number' => $hold->number, 'quantity' => (int) $hold->quantity] : null,
            'approvers'        => $record->status === 'pending' ? StockAdjustments::approvers($record->warehouse_uuid)->pluck('name')->values() : [],
            'cannot_decide'    => $record->status === 'pending' ? StockAdjustments::cannotDecide($record) : null,
            'is_undo'          => StockAdjustments::isUndo($record),
            'cannot_reverse'   => $record->status === 'pending' ? null : StockAdjustments::irreversible($record),
            'decided_by'       => $people($record->approved_by_uuid),
            'decided_at'       => $record->approved_at?->toIso8601String(),
            'reversal'         => $link($record->reversal()->first()),
            'reverses'         => $record->reversal_of_uuid ? $link(StockAdjustment::where('uuid', $record->reversal_of_uuid)->first()) : null,
            'files'            => File::where('subject_uuid', $record->uuid)->get()->map(fn ($file) => ['uuid' => $file->uuid, 'name' => $file->original_filename, 'url' => $file->url, 'is_image' => str_starts_with((string) $file->content_type, 'image/')]),
            'ledger'           => $this->ledger($record),
            'trail'            => Audit::where('company_uuid', session('company'))->where('auditable_uuid', $record->uuid)->orderByDesc('id')->get()->map(fn ($event) => ['id' => $event->public_id, 'action' => $event->action, 'by' => $people($event->performed_by_uuid ?? $event->created_by_uuid), 'reason' => $event->reason, 'at' => $event->created_at?->toIso8601String(), 'old' => $event->old_values, 'new' => $event->new_values, 'event_type' => $event->event_type, 'type' => $event->type]),
            'comments'         => Comment::where('subject_uuid', $record->uuid)->orderBy('created_at')->get()->map(fn ($one) => ['uuid' => $one->uuid, 'content' => $one->content, 'by' => $people($one->author_uuid), 'at' => $one->created_at?->toIso8601String()]),
        ]]);
    }

    /** POST stock-adjustments/{id}/comments { content } */
    public function comment(Request $request, string $id)
    {
        $record  = $this->record($id);
        $content = trim((string) $request->input('content'));
        if ($content === '') {
            return response()->error('Write a question first.', 422);
        }
        // Core guards whose comment it is and what it is on, so a plain create would lose them.
        $comment = (new Comment())->forceFill(['company_uuid' => session('company'), 'author_uuid' => session('user'), 'subject_uuid' => $record->uuid, 'subject_type' => StockAdjustment::class, 'content' => $content]);
        $comment->save();

        return response()->json(['uuid' => $comment->uuid]);
    }

    /** PUT stock-adjustments/{id}/details { reference, note }: the paper it goes with; figures never change */
    public function details(Request $request, string $id)
    {
        $record = $this->record($id);
        $record->fill($request->only(['reference', 'note', 'disposal']))->save();

        return response()->json(['uuid' => $record->uuid]);
    }

    private function record(string $id): StockAdjustment
    {
        return StockAdjustment::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id)->orWhere('number', $id))->firstOrFail();
    }

    /** Ledger rows it wrote: named by number, or for old ones the row written in the same moment. */
    private function ledger(StockAdjustment $record): array
    {
        $rows = StockTransaction::with('binLocation')->where('company_uuid', $record->company_uuid)->where('meta->adjustment_number', $record->number ?: '-')->get();
        if ($rows->isEmpty() && $record->created_at && ($record->status ?? 'posted') === 'posted') {
            $rows = StockTransaction::with('binLocation')->where('company_uuid', $record->company_uuid)->where('inventory_uuid', $record->inventory_uuid)->where('transaction_type', 'adjusted')->where('quantity', $record->quantity)->whereBetween('created_at', [$record->created_at->copy()->subSeconds(5), $record->created_at->copy()->addSeconds(5)])->get();
        }

        // movements written before bins were kept stand where their stock row does
        $place = $record->inventory?->binLocation?->bin_number;

        return $rows->map(fn ($row) => ['id' => $row->public_id, 'at' => ($row->transaction_created_at ?? $row->created_at)?->toIso8601String(), 'type' => $row->transaction_type, 'location' => $row->bin_location_uuid ? $row->binLocation?->bin_number : $place, 'lot' => $row->lot_number, 'change' => (int) $row->quantity, 'balance' => $row->balance_after])->values()->all();
    }

    private function base()
    {
        return DB::table('pallet_stock_adjustment as a')->leftJoin('pallet_products as p', 'p.uuid', '=', 'a.product_uuid')->leftJoin('pallet_product_variants as v', 'v.uuid', '=', 'a.variant_uuid')->leftJoin('pallet_warehouses as w', 'w.uuid', '=', 'a.warehouse_uuid')
            ->leftJoin('pallet_inventories as i', 'i.uuid', '=', 'a.inventory_uuid')->leftJoin('pallet_bin_locations as b', 'b.uuid', '=', 'i.bin_location_uuid')->leftJoin('pallet_batches as l', 'l.uuid', '=', 'i.batch_uuid')->leftJoin('users as u', 'u.uuid', '=', 'a.created_by_uuid')
            ->where('a.company_uuid', session('company'))->whereNull('a.deleted_at');
    }

    private function found(Request $request, bool $byView = true)
    {
        $like = '%' . addcslashes(trim((string) $request->input('query')), '%_\\') . '%';
        $sort = (string) $request->input('sort', '-at');
        $by   = ['at' => 'a.created_at', 'number' => 'a.number', 'product' => 'p.name', 'change' => 'a.quantity'][ltrim($sort, '-')] ?? 'a.created_at';

        return $this->base()
            ->when($byView ? $request->input('view') : null, fn ($query, $view) => match ($view) {
                'pending', 'rejected' => $query->where('a.status', $view),
                'reversed'            => $query->whereRaw(self::REVERSED),
                'posted'              => $query->where(fn ($where) => $where->whereNull('a.status')->orWhere('a.status', 'posted'))->whereRaw('not ' . self::REVERSED),
                default               => $query,
            })
            ->when($request->input('warehouse'), fn ($query, $id) => $query->where(fn ($where) => $where->where('w.uuid', $id)->orWhere('w.public_id', $id)))
            ->when($request->input('product'), fn ($query, $id) => $query->where(fn ($where) => $where->where('p.uuid', $id)->orWhere('p.public_id', $id)))
            ->when($request->input('from'), fn ($query, $day) => $query->where('a.created_at', '>=', Carbon::parse($day)->startOfDay()))
            ->when($request->input('to'), fn ($query, $day) => $query->where('a.created_at', '<=', Carbon::parse($day)->endOfDay()))
            ->when($like !== '%%', fn ($query) => $query->where(function ($where) use ($like) {
                foreach (['a.number', 'a.public_id', 'a.reason', 'a.reason_code', 'a.reference', 'a.note', 'p.name', 'p.sku', 'v.sku', 'i.lot_number', 'l.batch_number', 'w.name'] as $column) {
                    $where->orWhere($column, 'like', $like);
                }
            }))
            ->orderBy($by, str_starts_with($sort, '-') ? 'desc' : 'asc')->orderByDesc('a.id');
    }

    private function rows($query)
    {
        return $query->select(['a.uuid', 'a.public_id', 'a.number', 'a.created_at', 'a.type', 'a.reason', 'a.reason_code', 'a.reference', 'a.note', 'a.status', 'a.before_quantity', 'a.after_quantity', 'a.quantity', 'a.product_uuid', 'a.inventory_uuid', 'a.warehouse_uuid', 'p.name as product', 'p.public_id as product_id', 'p.deleted_at as product_gone', 'p.currency', 'p.sku', 'v.name as variant', 'v.sku as variant_sku', 'w.name as warehouse', 'w.public_id as warehouse_id', 'i.public_id as row_id', 'i.deleted_at as row_gone', 'b.bin_number as location', 'u.name as by'])
            ->selectRaw('coalesce(i.lot_number, l.batch_number) as lot, coalesce(i.unit_cost, p.unit_cost) as cost, ' . self::REVERSED . ' as is_reversed')
            ->get()->map(fn ($row) => [
                'uuid'    => $row->uuid, 'public_id' => $row->public_id, 'number' => $row->number ?: $row->public_id, 'at' => Carbon::parse($row->created_at)->toIso8601String(),
                'product' => $row->product, 'product_id' => $row->product_gone ? null : $row->product_id, 'product_uuid' => $row->product_uuid, 'sku' => $row->variant_sku ?: $row->sku, 'variant' => $row->variant, 'warehouse' => $row->warehouse, 'warehouse_id' => $row->warehouse_id,
                'row_id'  => $row->row_gone ? null : $row->row_id, 'inventory_uuid' => $row->inventory_uuid, 'location' => $row->location, 'lot' => $row->lot, 'reason' => $row->reason_code ?: $row->reason, 'reason_text' => $row->reason, 'kind' => $row->type, 'reference' => $row->reference, 'note' => $row->note,
                'before'  => $row->before_quantity, 'after' => $row->after_quantity, 'change' => (int) $row->quantity, 'value' => $row->cost !== null ? round((float) $row->cost * (int) $row->quantity, 2) : null, 'currency' => $row->currency ?: PalletSettings::get('general.currency'),
                'by'      => $row->by, 'state' => $row->is_reversed ? 'reversed' : ($row->status ?: 'posted'),
            ]);
    }
}
