<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\StockTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What happened to a sales order, newest first: its audit trail, the comments on it and what extensions know. */
class SalesTimeline
{
    /** The groups Pallet names; an extension's events come under its own. */
    public const KINDS = ['stock', 'status', 'changes', 'emails', 'comments'];

    /** @return array<int, array<string, mixed>> */
    public static function events(SalesOrder $order): array
    {
        $audits = Audit::where('auditable_uuid', $order->uuid)->where('auditable_type', SalesOrder::class)->orderByDesc('id')->limit(400)->get()->map(function ($audit) {
            $isShipped = $audit->event_type === AuditEventType::SO_FULFILLED;
            $meta      = (array) $audit->meta;

            return [
                'id'   => $audit->public_id ?: $audit->uuid, 'at' => $audit->created_at?->toIso8601String(), 'order' => [$audit->created_at?->timestamp ?? 0, 2, $audit->id], 'kind' => $isShipped ? 'stock' : (in_array($audit->type, self::KINDS, true) ? $audit->type : 'status'),
                'by'   => StockControl::person($audit->performed_by_uuid)['name'] ?? null, 'action' => $isShipped ? 'Shipped' : $audit->action, 'why' => $audit->reason,
                'meta' => $isShipped ? ['units' => (int) collect((array) data_get($meta, 'fulfilled_items'))->sum('quantity_fulfilled'), 'is_all' => $audit->type === 'fulfilled'] : $meta,
            ];
        });
        $comments = DB::table('comments as c')->leftJoin('users as u', 'u.uuid', '=', 'c.author_uuid')->where('c.subject_uuid', $order->uuid)->whereNull('c.deleted_at')->orderByDesc('c.id')->limit(200)->get(['c.id', 'c.uuid', 'c.content', 'c.created_at', 'u.name'])
            ->map(fn ($row) => ['id' => $row->uuid, 'at' => StockControl::at($row->created_at), 'order' => [strtotime($row->created_at), 1, $row->id], 'kind' => 'comments', 'by' => $row->name, 'action' => 'Comment', 'why' => null, 'meta' => ['comment' => $row->content]]);
        $events = $audits->toBase()->concat($comments);
        if (!$audits->contains('action', 'Created')) {
            $events->push(['id' => "{$order->uuid}-made", 'at' => $order->created_at?->toIso8601String(), 'order' => [$order->created_at?->timestamp ?? 0, 0, 0], 'kind' => 'status', 'by' => StockControl::person($order->created_by_uuid)['name'] ?? null, 'action' => 'Created', 'why' => null, 'meta' => ['channel' => $order->channel ?: 'manual']]);
        }
        foreach (Extensions::collect(Extensions::SALES_TIMELINE, $order) as $event) {
            $events->push((array) $event + ['id' => null, 'at' => null, 'kind' => 'extension', 'by' => null, 'action' => '', 'why' => null, 'meta' => [], 'is_ext' => true, 'order' => [strtotime((string) data_get($event, 'at')) ?: 0, 3, 0]]);
        }

        return $events->sort(fn ($a, $b) => $b['order'] <=> $a['order'])->map(fn ($event) => array_diff_key($event, ['order' => 1]))->values()->all();
    }

    /** Stock movements made for this order, newest first. */
    public static function ledger(SalesOrder $order, int $limit = 200): Collection
    {
        $rows  = StockTransaction::with(['product' => fn ($query) => $query->withOnly([])])->where('company_uuid', $order->company_uuid)->where('meta->sales_order_uuid', $order->uuid)->orderByDesc('id')->limit($limit)->get();
        $names = DB::table('pallet_warehouses')->whereIn('uuid', $rows->pluck('destination_uuid')->filter()->unique())->pluck('name', 'uuid');
        $bins  = DB::table('pallet_bin_locations')->whereIn('uuid', $rows->pluck('bin_location_uuid')->filter()->unique())->pluck('bin_number', 'uuid');

        return $rows->toBase()->map(fn ($row) => [
            'id'    => $row->public_id, 'at' => Carbon::parse($row->transaction_date_at ?? $row->created_at)->toIso8601String(), 'type' => $row->transaction_type, 'product' => $row->product?->name, 'product_uuid' => $row->product_uuid, 'lot' => $row->lot_number, 'warehouse' => $names[$row->destination_uuid] ?? null, 'location' => $bins[$row->bin_location_uuid] ?? null,
            'units' => (int) $row->quantity, 'on_hand' => $row->balance_after, 'available' => data_get($row->meta, 'available_after'), 'hold' => data_get($row->meta, 'reservation'), 'by' => StockControl::person($row->created_by_uuid)['name'] ?? null,
        ]);
    }
}
