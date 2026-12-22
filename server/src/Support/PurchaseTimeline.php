<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\Audit;
use Fleetbase\Pallet\Models\AuditEventType;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseRevision;
use Illuminate\Support\Facades\DB;

/** What happened to a purchase order, newest first: its audit trail and the comments on it. */
class PurchaseTimeline
{
    public const KINDS = ['status', 'receipts', 'emails', 'comments', 'changes'];

    /** @return array<int, array<string, mixed>> */
    public static function events(PurchaseOrder $order): array
    {
        $audits = Audit::where('auditable_uuid', $order->uuid)->where('auditable_type', PurchaseOrder::class)->orderByDesc('id')->limit(400)->get()->map(function ($audit) {
            $meta = (array) $audit->meta;

            return [
                'id'     => $audit->public_id ?: $audit->uuid, 'at' => $audit->created_at?->toIso8601String(), 'order' => [$audit->created_at?->timestamp ?? 0, 2, $audit->id],
                'kind'   => match (true) {
                    $audit->event_type === AuditEventType::PO_RECEIVED    => 'receipts',
                    in_array($audit->type, ['emails', 'changes'])         => $audit->type,
                    in_array($audit->type, ['changed', 'created'])        => 'changes',
                    default                                               => 'status',
                },
                'by'     => data_get($meta, 'from_supplier') ? null : (StockControl::person(data_get($meta, 'by') ?: $audit->performed_by_uuid)['name'] ?? null), 'is_supplier' => (bool) data_get($meta, 'from_supplier'),
                'action' => $audit->event_type === AuditEventType::PO_RECEIVED ? 'Received' : $audit->action, 'why' => $audit->reason,
                'meta'   => $audit->event_type === AuditEventType::PO_RECEIVED ? ['units' => (int) collect((array) data_get($meta, 'received_items'))->sum('quantity_received'), 'number' => data_get($meta, 'receipt_number'), 'products' => self::received((array) data_get($meta, 'received_items'))] : $meta,
            ];
        });
        $comments = DB::table('comments as c')->leftJoin('users as u', 'u.uuid', '=', 'c.author_uuid')->where('c.subject_uuid', $order->uuid)->whereNull('c.deleted_at')->orderByDesc('c.id')->limit(200)->get(['c.id', 'c.uuid', 'c.content', 'c.created_at', 'u.name'])
            ->map(fn ($row) => ['id' => $row->uuid, 'at' => StockControl::at($row->created_at), 'order' => [strtotime($row->created_at), 1, $row->id], 'kind' => 'comments', 'by' => $row->name, 'is_supplier' => false, 'action' => 'Comment', 'why' => null, 'meta' => ['comment' => $row->content]]);
        $events = $audits->concat($comments);
        if (!$audits->contains('action', 'Created')) {
            $events->push(['id' => "{$order->uuid}-made", 'at' => $order->created_at?->toIso8601String(), 'order' => [$order->created_at?->timestamp ?? 0, 0, 0], 'kind' => 'changes', 'by' => StockControl::person($order->created_by_uuid)['name'] ?? null, 'is_supplier' => false, 'action' => 'Created', 'why' => null, 'meta' => ['source' => $order->source, 'lines' => null]]);
        }

        return $events->sort(fn ($a, $b) => $b['order'] <=> $a['order'])->map(fn ($event) => array_diff_key($event, ['order' => 1]))->values()->all();
    }

    /** @return array<int, array{name: ?string, units: int}> */
    private static function received(array $items): array
    {
        $names = DB::table('pallet_products')->whereIn('uuid', array_filter(array_column($items, 'product_uuid')))->pluck('name', 'uuid');

        return array_map(fn ($item) => ['name' => $names[$item['product_uuid'] ?? ''] ?? null, 'units' => (int) ($item['quantity_received'] ?? 0)], $items);
    }

    /** The versions, newest first. An order sent before versions were kept has one. */
    public static function revisions(PurchaseOrder $order): array
    {
        if (!$order->sent_at && (int) $order->revision < 2) {
            return [];
        }
        Purchasing::keepFirst($order);
        $rows = PurchaseRevision::where('purchase_order_uuid', $order->uuid)->orderByDesc('revision')->get();
        $wait = PurchaseApprovals::current($order);

        return $rows->map(fn ($row) => [
            'uuid'     => $row->uuid, 'revision' => $row->revision, 'status' => $row->status, 'saved_at' => $row->created_at?->toIso8601String(), 'by' => StockControl::person($row->created_by_uuid)['name'] ?? null, 'changes' => (array) $row->diff, 'note' => $row->note, 'source' => $row->diff ? null : ($order->source ?: 'manual'),
            'total'    => (float) $row->total, 'change' => $row->previous_total !== null ? (float) $row->total - (float) $row->previous_total : null, 'approved_by' => StockControl::person($row->approved_by_uuid)['name'] ?? null, 'waits_for' => $row->status === 'awaiting' && $wait ? StockControl::person($wait->approver_uuid)['name'] ?? null : null,
            'sent_at'  => $row->sent_at?->toIso8601String(), 'confirmed_at' => $row->confirmed_at?->toIso8601String(), 'is_current' => $row->revision === max(1, (int) $order->revision), 'lines' => array_map(fn ($line) => $line + ['net' => Purchasing::net($line)], (array) data_get($row->snapshot, 'lines', [])),
        ])->all();
    }
}
