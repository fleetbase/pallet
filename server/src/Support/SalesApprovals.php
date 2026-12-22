<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Models\SalesApproval;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Notifications\SalesApprovalRequested;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Reserving stock for an order before it is allocated, and the two things on a sales order
 * that need approval: reserving more than the limit and going over a customer's credit.
 * Whoever has `approve sales-order` can decide both, their own included.
 *
 * A reserve is a soft hold: it runs out, and it gives way when something firm needs the units.
 */
class SalesApprovals
{
    public const RIGHT = 'approve sales-order';

    /* ── Reserving ──────────────────────────────────────────────────────── */

    /** What can be reserved for each line, for how long, and how far this person may go. */
    public static function reservable(SalesOrder $order): array
    {
        $order->loadMissing(['items.product', 'items.variant', 'customer', 'warehouse']);
        $share = OrderAllocation::share($order->items, OrderAllocation::holdsOf($order));
        $house = $order->warehouse;
        $lines = $order->items->sortBy([['position', 'asc'], ['id', 'asc']])->map(function ($item) use ($order, $share) {
            $house = $item->warehouse_uuid ?? $order->warehouse_uuid;
            $free  = $house ? (int) Holds::rows($item->product_uuid, $item->variant_uuid, $house)->sum('available_quantity') : 0;

            return Selling::line($item) + ['want' => max(0, OrderAllocation::outstanding($item) - $share[$item->uuid]['held']), 'held' => $share[$item->uuid]['held'], 'free' => $free];
        })->filter(fn ($line) => $line['want'] > 0)->values();

        return [
            'order'     => ['uuid' => $order->uuid, 'public_id' => $order->public_id, 'number' => $order->order_number, 'customer' => $order->customer?->name, 'warehouse' => $house?->name],
            'lines'     => $lines->all(), 'limit' => self::limit(), 'used' => self::reserved($order), 'hours' => (int) (PalletSettings::get('reservations.hold_expiry_hours') ?: 48), 'can_approve' => Access::can(self::RIGHT),
            'approvers' => Access::people(self::RIGHT)->pluck('name')->values()->all(), 'allocators' => self::refusal($order) ? Access::people('allocate sales-order')->pluck('name')->values()->all() : [], 'refusal' => self::refusal($order), 'waiting' => self::shown(self::waiting($order, 'reserve')),
        ];
    }

    private static function refusal(SalesOrder $order): ?string
    {
        return match (true) {
            in_array($order->status, SalesOrder::ENDED, true) => "{$order->order_number} is finished, so there is nothing to reserve.",
            !$order->warehouse                                => "Say which warehouse {$order->order_number} ships from first.",
            default                                           => Access::refusal('allocate sales-order'),
        };
    }

    /** Units this person may have reserved for one order; null when there is no limit for them. */
    private static function limit(): ?int
    {
        $limit = PalletSettings::get('sales.reserve_limit');

        return !is_numeric($limit) || Access::can(self::RIGHT) ? null : (int) $limit;
    }

    private static function reserved(SalesOrder $order): int
    {
        return (int) OrderAllocation::holdsOf($order)->filter(fn ($hold) => OrderAllocation::isSoft($hold))->sum('quantity');
    }

    /**
     * Reserve units, or ask for it.
     *
     * @param array{lines: array<string, int>, hours?: int, note?: ?string, ask?: bool} $data
     *
     * @return array{units: int, numbers: string[], asked: ?array}
     */
    public static function reserve(SalesOrder $order, array $data): array
    {
        return DB::transaction(function () use ($order, $data) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if ($why = self::refusal($order)) {
                throw new \RuntimeException($why);
            }
            $lines = array_filter(array_map('intval', (array) ($data['lines'] ?? [])), fn ($units) => $units > 0);
            $units = array_sum($lines);
            $hours = max(1, (int) ($data['hours'] ?? 48));
            $note  = trim((string) ($data['note'] ?? '')) ?: null;
            if ($units < 1) {
                throw new \RuntimeException('Say how many units to reserve.');
            }
            $limit  = self::limit();
            $isOver = $limit !== null && $units + self::reserved($order) > $limit;
            if (!empty($data['ask'])) {
                if (self::waiting($order, 'reserve')) {
                    throw new \RuntimeException('A larger reservation for this order is already waiting for approval.');
                }

                return ['units' => 0, 'numbers' => [], 'asked' => self::shown(self::ask($order, ['kind' => 'reserve', 'units' => $units, 'payload' => ['lines' => $lines, 'hours' => $hours], 'why' => $note]))];
            }
            if ($isOver) {
                throw new \RuntimeException("You can reserve up to {$limit} units for an order. Ask for approval to reserve more.");
            }

            return ['units' => $units, 'numbers' => self::keep($order, $lines, $hours, $note), 'asked' => null];
        });
    }

    /** @return string[] the holds' numbers */
    private static function keep(SalesOrder $order, array $lines, int $hours, ?string $note): array
    {
        $numbers = [];
        $share   = OrderAllocation::share($order->items, OrderAllocation::holdsOf($order));
        foreach ($lines as $uuid => $units) {
            $item = $order->items->firstWhere('uuid', $uuid) ?? throw new \RuntimeException('A line of this order could not be found.');
            $want = OrderAllocation::outstanding($item) - $share[$uuid]['held'];
            $name = Selling::line($item)['name'];
            if ($units > $want) {
                throw new \RuntimeException("{$name} needs {$want} more, not {$units}.");
            }
            $holds = Holds::hold([
                'product_uuid'     => $item->product_uuid, 'variant_uuid' => $item->variant_uuid, 'warehouse_uuid' => $item->warehouse_uuid ?? $order->warehouse_uuid, 'quantity' => $units, 'type' => 'soft', 'expires_at' => now()->addHours($hours),
                'sales_order_uuid' => $order->uuid, 'customer_uuid' => $order->customer_uuid, 'customer_type' => $order->customer_type, 'note' => $note, 'label' => $order->order_number,
            ]);
            InventoryReservation::whereIn('uuid', array_map(fn ($hold) => $hold->uuid, $holds))->update(['sales_order_item_uuid' => $item->uuid]);
            array_push($numbers, ...array_map(fn ($hold) => $hold->number, $holds));
        }
        Selling::log($order, 'Reserved', 'stock', ['units' => array_sum($lines), 'numbers' => $numbers, 'until' => now()->addHours($hours)->toIso8601String()], $note);

        return $numbers;
    }

    /* ── Asking ─────────────────────────────────────────────────────────── */

    public static function waiting(SalesOrder $order, ?string $kind = null): ?SalesApproval
    {
        return SalesApproval::where('sales_order_uuid', $order->uuid)->where('status', 'waiting')->when($kind, fn ($query) => $query->where('kind', $kind))->orderByDesc('id')->first();
    }

    private static function ask(SalesOrder $order, array $what): SalesApproval
    {
        $people = Access::people(self::RIGHT)->where('uuid', '!=', session('user'));
        $ask    = SalesApproval::create($what + ['company_uuid' => $order->company_uuid, 'sales_order_uuid' => $order->uuid, 'status' => 'waiting', 'requested_by_uuid' => session('user')]);
        Selling::log($order, 'Approval asked', 'status', ['kind' => $ask->kind, 'units' => $ask->units, 'amount' => $ask->amount], $ask->why);
        $people->isNotEmpty() && Notification::send($people, new SalesApprovalRequested($order, $ask));

        return $ask;
    }

    /** Ask for an order to go over the customer's credit. */
    public static function askCredit(SalesOrder $order, ?string $why = null): SalesApproval
    {
        return DB::transaction(function () use ($order, $why) {
            $credit = Selling::credit($order->customer_uuid, Selling::totalsOf($order)['total'], $order->currency, $order->uuid);
            if (!$credit || $credit['over'] < 1) {
                throw new \RuntimeException('This order is within the customer’s credit limit.');
            }
            if (self::waiting($order, 'credit')) {
                throw new \RuntimeException('Approval was already asked for this order.');
            }
            $order->update(['credit_state' => 'waiting']);

            return self::ask($order, ['kind' => 'credit', 'amount' => $credit['over'], 'payload' => $credit, 'why' => trim((string) $why) ?: null]);
        });
    }

    public static function decide(SalesOrder $order, bool $isApproved, ?string $reason = null, ?string $kind = null): SalesApproval
    {
        return DB::transaction(function () use ($order, $isApproved, $reason, $kind) {
            $order = SalesOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $ask   = self::waiting($order, $kind) ?? throw new \RuntimeException('Nothing on this order waits for approval.');
            if ($why = Access::refusal(self::RIGHT)) {
                throw new \RuntimeException($why);
            }
            $reason = trim((string) $reason) ?: null;
            if (!$isApproved && !$reason) {
                throw new \RuntimeException('Say why, so whoever asked knows what to change.');
            }
            if ($ask->kind === 'credit') {
                // agreed up to this total; a larger one asks again
                $order->update(['credit_state' => $isApproved ? 'approved' : 'rejected']);
            } elseif ($isApproved) {
                self::keep($order, (array) data_get($ask->payload, 'lines'), (int) data_get($ask->payload, 'hours', 48), $ask->why);
            }
            $ask->fill(['status' => $isApproved ? 'approved' : 'rejected', 'decided_by_uuid' => session('user'), 'decided_at' => now(), 'reason' => $reason])->save();
            Selling::log($order, $isApproved ? 'Approved' : 'Rejected', 'status', ['kind' => $ask->kind, 'units' => $ask->units, 'amount' => $ask->amount], $reason);
            $who = \Fleetbase\Models\User::where('uuid', $ask->requested_by_uuid)->first();
            $who && $who->uuid !== session('user') && Notification::send($who, new SalesApprovalRequested($order, $ask));

            return $ask;
        });
    }

    public static function withdraw(SalesOrder $order): void
    {
        $ask = self::waiting($order) ?? throw new \RuntimeException('Nothing on this order waits for approval.');
        $ask->update(['status' => 'withdrawn']);
        $ask->kind === 'credit' && $order->update(['credit_state' => null]);
        Selling::log($order, 'Approval withdrawn', 'status', ['kind' => $ask->kind]);
    }

    public static function shown(?SalesApproval $ask): ?array
    {
        return $ask ? ['uuid' => $ask->uuid, 'kind' => $ask->kind, 'units' => $ask->units, 'amount' => $ask->amount, 'why' => $ask->why, 'by' => StockControl::person($ask->requested_by_uuid)['name'] ?? null, 'is_mine' => $ask->requested_by_uuid === session('user'), 'at' => $ask->created_at?->toIso8601String(), 'cannot_decide' => Access::refusal(self::RIGHT)] : null;
    }
}
