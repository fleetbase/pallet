<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Models\User;
use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Models\PurchaseRevision;
use Fleetbase\Pallet\Notifications\PurchaseApprovalRequested;
use Fleetbase\Pallet\Notifications\PurchaseDecided;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Whether a purchase order has to be approved, who was asked, and what they said.
 *
 * A rule names a range of totals (minor units of the company's currency, above `from` up to and
 * including `to`) and what else it is limited to.
 * A rule says whether an order has to be approved (`approval`), never by whom: that is everybody with
 * the permission to approve purchase orders, administrators included. No rule that asks means
 * submitting approves.
 */
class PurchaseApprovals
{
    public const RULES = [
        ['id' => 'small', 'kind' => 'total', 'from' => null, 'to' => 100000, 'approval' => false],
        ['id' => 'large', 'kind' => 'total', 'from' => 100000, 'to' => null, 'approval' => true],
        ['id' => 'first', 'kind' => 'first', 'from' => null, 'to' => null, 'approval' => true],
    ];
    public const REASONS = ['price', 'quantity', 'not_needed', 'budget', 'supplier', 'other'];

    /* ── Rules ──────────────────────────────────────────────────────────── */

    public static function rules(): array
    {
        $stored = PalletSettings::get('purchasing.approval.rules');

        // rules saved before approval was a permission name approvers instead
        return is_array($stored) ? array_map(fn ($rule) => \Illuminate\Support\Arr::except($rule, 'steps') + ['approval' => !empty($rule['steps'])], $stored) : self::RULES;
    }

    /** Rules as they are stored: only what one can say, and nothing that ends before it starts. */
    public static function clean(array $rules): array
    {
        $amount = fn ($value) => $value === null || $value === '' ? null : max(0, (int) round((float) $value));

        return collect($rules)->map(function ($rule) use ($amount) {
            $kind = data_get($rule, 'kind') === 'first' ? 'first' : 'total';

            return array_filter(['id' => (string) (data_get($rule, 'id') ?: Str::random(8)), 'kind' => $kind, 'warehouse_uuid' => data_get($rule, 'warehouse_uuid'), 'supplier_uuid' => data_get($rule, 'supplier_uuid'), 'category_uuid' => data_get($rule, 'category_uuid')]) + ['from' => $kind === 'first' ? null : ($amount(data_get($rule, 'from')) ?: null), 'to' => $kind === 'first' ? null : $amount(data_get($rule, 'to')), 'approval' => $kind === 'first' || data_get($rule, 'approval')];
        })->filter(fn ($rule) => $rule['kind'] === 'first' || $rule['to'] === null || $rule['to'] > (int) $rule['from'])->values()->all();
    }

    /**
     * The total in the company's currency, or null when its currency has no rate.
     */
    public static function inCompanyCurrency(float $total, ?string $currency): ?float
    {
        $home = strtoupper(PalletSettings::currency());
        if (!$currency || strtoupper($currency) === $home) {
            return $total;
        }
        $rate = collect((array) PalletSettings::get('purchasing.approval.rates', []))->firstWhere('currency', strtoupper($currency));

        return (float) data_get($rate, 'rate') > 0 ? $total * (float) $rate['rate'] : null;
    }

    /**
     * Whether one total has to be approved: `steps` has one when it has to, with the rule that says so.
     *
     * @param array{total: float, currency?: ?string, warehouse_uuid?: ?string, supplier_uuid?: ?string, categories?: string[], is_first?: bool} $what
     * @param array<int, array<string, mixed>>|null                                                                                              $rules other rules than the saved ones
     */
    public static function match(array $what, ?array $rules = null): array
    {
        $rules = collect($rules ?? self::rules());
        $total = self::inCompanyCurrency((float) $what['total'], $what['currency'] ?? null);
        $fits  = fn ($rule) => (empty($rule['warehouse_uuid']) || $rule['warehouse_uuid'] === ($what['warehouse_uuid'] ?? null))
            && (empty($rule['supplier_uuid']) || $rule['supplier_uuid'] === ($what['supplier_uuid'] ?? null))
            && (empty($rule['category_uuid']) || in_array($rule['category_uuid'], $what['categories'] ?? [], true));
        $exact = fn ($rule) => (int) !empty($rule['warehouse_uuid']) + (int) !empty($rule['supplier_uuid']) + (int) !empty($rule['category_uuid']);
        $bands = $rules->where('kind', 'total')->filter($fits);
        // without a rate nobody can say how much it is, so the most careful rule answers
        $band = $total === null
            ? $bands->sortByDesc(fn ($rule) => (int) $rule['approval'] * 1e15 + (int) $rule['from'])->first()
            : $bands->filter(fn ($rule) => $total > (int) $rule['from'] && ($rule['to'] === null || $total <= $rule['to']))->sortByDesc($exact)->first();
        $rule = match (true) {
            (bool) ($band['approval'] ?? false)                                                      => $total === null ? 'rate' : 'total:' . (int) $band['from'] . ':' . $band['to'],
            !empty($what['is_first']) && $rules->where('kind', 'first')->filter($fits)->isNotEmpty() => 'first',
            default                                                                                  => null,
        };

        return ['rule' => $band, 'total' => $total, 'steps' => $rule ? [['rule' => $rule]] : []];
    }

    /** The approval an order needs now, with the people who can give it. */
    public static function plan(PurchaseOrder $order): array
    {
        $order->loadMissing('items.product');

        return self::withPeople(self::match([
            'total'         => Purchasing::totalsOf($order)['total'], 'currency' => $order->currency, 'warehouse_uuid' => $order->warehouse_uuid, 'supplier_uuid' => $order->supplier_uuid,
            'categories'    => $order->items->map(fn ($item) => $item->product?->category_uuid)->filter()->unique()->values()->all(), 'is_first' => self::isFirst($order->supplier_uuid, $order->uuid),
        ])['steps']);
    }

    /** Whether nothing was ever ordered from a supplier. */
    public static function isFirst(?string $supplier, ?string $except = null): bool
    {
        return $supplier && !PurchaseOrder::where('company_uuid', session('company'))->where('supplier_uuid', $supplier)->when($except, fn ($query) => $query->where('uuid', '!=', $except))->whereNotIn('status', ['draft', 'awaiting_approval', 'approved', 'cancelled'])->exists();
    }

    public static function withPeople(array $steps): array
    {
        $people = $steps ? self::people()->map(fn ($person) => ['uuid' => $person->uuid, 'name' => $person->name, 'is_me' => $person->uuid === session('user')])->sortBy('is_me')->values()->all() : [];

        return collect($steps)->values()->map(fn ($step, $at) => $step + ['step' => $at + 1, 'people' => $people])->all();
    }

    /** Everybody who may approve purchase orders. @return Collection<int, User> */
    public static function people(): Collection
    {
        return Access::people('approve purchase-order');
    }

    /* ── Asking ─────────────────────────────────────────────────────────── */

    /** What stops a draft from going on, in words, one sentence each. */
    public static function problems(PurchaseOrder $order): array
    {
        $order->loadMissing(['items.product', 'supplier', 'warehouse']);
        $name = fn ($item) => $item->product?->name ?? $item->sku ?? 'A line';

        return array_values(array_filter([
            $order->supplier ? null : 'Pick a supplier first.',
            Purchasing::isOnHold($order->supplier) ? "{$order->supplier?->name} is on hold, so nothing new can be ordered from them." : null,
            $order->warehouse ? null : 'Say which warehouse it ships to.',
            $order->expected_delivery_at ? null : 'Say when it is expected.',
            $order->items->isEmpty() ? 'Add at least one line.' : null,
            ...$order->items->filter(fn ($item) => (int) $item->quantity < 1)->map(fn ($item) => "{$name($item)} needs a quantity.")->all(),
            ...$order->items->filter(fn ($item) => $item->unit_cost === null)->map(fn ($item) => "{$name($item)} needs a unit cost.")->all(),
        ]));
    }

    /**
     * Submit a draft. Without a rule that asks for somebody it is approved at once.
     *
     * @param array{approver_uuid?: ?string, message?: ?string} $data
     */
    public static function submit(PurchaseOrder $order, array $data = []): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $data) {
            $order = PurchaseOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (Purchasing::stage($order) !== 'draft') {
                throw new \RuntimeException("{$order->order_number} is not a draft any more.");
            }
            if ($problems = self::problems($order)) {
                throw new \RuntimeException(implode(' ', $problems));
            }
            $order->submitted_by_uuid = session('user');
            $steps                    = self::plan($order);
            $order->fill(['submitted_at' => now(), 'rejected_at' => null, 'send_error' => null, 'status' => $steps ? 'awaiting_approval' : 'approved', 'approved_at' => $steps ? null : now()]);
            $order->save();
            if (!$steps) {
                Purchasing::log($order, 'Approved', 'status', ['because' => 'no_rule']);

                return $order->fresh();
            }
            self::ask($order, $steps, $data['approver_uuid'] ?? null, $data['message'] ?? null);

            return $order->fresh();
        });
    }

    /** Write down that it waits, and tell whoever was asked. Anybody else with the permission can answer too. */
    public static function ask(PurchaseOrder $order, array $steps, ?string $approver, ?string $message): void
    {
        $revision = max(1, (int) $order->revision);
        PurchaseApproval::where('purchase_order_uuid', $order->uuid)->whereIn('status', ['waiting', 'queued'])->update(['status' => 'withdrawn']);
        $days   = (int) PalletSettings::get('purchasing.approval.expires_days', 14);
        $step   = $steps[0];
        $people = array_column($step['people'], 'uuid');
        if (!$people) {
            throw new \RuntimeException('Nobody here has permission to approve purchase orders. Give somebody that permission in IAM first.');
        }
        $asked = PurchaseApproval::create([
            'company_uuid'  => $order->company_uuid, 'purchase_order_uuid' => $order->uuid, 'revision' => $revision, 'step' => 1, 'rule' => $step['rule'], 'who' => 'permission', 'candidates' => $people,
            'approver_uuid' => in_array($approver, $people, true) ? $approver : $people[0], 'requested_by_uuid' => session('user'), 'message' => trim((string) $message) ?: null,
            'status'        => 'waiting', 'token' => Str::random(48), 'asked_at' => now(), 'expires_at' => $days > 0 ? now()->addDays($days) : null,
        ]);
        Purchasing::log($order, 'Submitted', 'status', ['to' => StockControl::person($asked->approver_uuid)['name'] ?? null, 'message' => $asked->message, 'revision' => $revision]);
        self::tell($asked, $order);
    }

    /** The step that is waiting for somebody. */
    public static function current(PurchaseOrder $order): ?PurchaseApproval
    {
        return PurchaseApproval::where('purchase_order_uuid', $order->uuid)->where('status', 'waiting')->orderBy('step')->first();
    }

    /** The steps of the last time it was asked, oldest first. */
    public static function steps(PurchaseOrder $order): Collection
    {
        return PurchaseApproval::where('purchase_order_uuid', $order->uuid)->orderByDesc('id')->get()->unique('step')->sortBy('step')->values();
    }

    /** Why this person may not decide it, or null: the permission says so, whoever was asked. */
    public static function cannotDecide(?string $user = null): ?string
    {
        return Access::refusal('approve purchase-order', $user);
    }

    /* ── Deciding ───────────────────────────────────────────────────────── */

    public static function approve(PurchaseOrder $order, ?string $comment = null, ?string $as = null): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $comment, $as) {
            [$order, $step] = self::lock($order, $as);
            $step->fill(['status' => 'approved', 'decided_by_uuid' => $as ?? session('user'), 'decided_at' => now(), 'comment' => trim((string) $comment) ?: null])->save();
            Purchasing::log($order, 'Approved', 'status', ['rule' => $step->rule, 'step' => $step->step, 'comment' => $step->comment, 'revision' => $step->revision, 'by' => $as]);
            PurchaseApproval::where('purchase_order_uuid', $order->uuid)->where('status', 'queued')->update(['status' => 'withdrawn']);
            self::finish($order);

            return $order->fresh();
        });
    }

    /** Everybody agreed: the order, or its revision, may go to the supplier. */
    private static function finish(PurchaseOrder $order): void
    {
        $last = PurchaseApproval::where('purchase_order_uuid', $order->uuid)->where('status', 'approved')->orderByDesc('decided_at')->first();
        if ($order->revision_state === 'awaiting') {
            $revision = PurchaseRevision::where('purchase_order_uuid', $order->uuid)->where('revision', $order->revision)->first();
            $revision?->fill(['status' => 'approved', 'approved_by_uuid' => $last?->decided_by_uuid, 'approved_at' => now()])->save();
            $order->revision_state = data_get($revision, 'send.resend', true) ? 'to_send' : null;
        } else {
            $order->fill(['status' => 'approved', 'approved_at' => now()]);
        }
        $order->save();
        self::answer($order, $last, 'approved');
    }

    /**
     * @param array{reason: string, comment: string, keep_earlier?: bool, lines?: array<string, string>} $why lines: item uuid to what is wrong with it
     */
    public static function reject(PurchaseOrder $order, array $why, ?string $as = null): PurchaseOrder
    {
        if (!in_array($why['reason'] ?? null, self::REASONS, true) || trim((string) ($why['comment'] ?? '')) === '') {
            throw new \RuntimeException('Say why: a reason and a comment.');
        }

        return DB::transaction(function () use ($order, $why, $as) {
            [$order, $step] = self::lock($order, $as);
            $keeps          = (bool) ($why['keep_earlier'] ?? true);
            $step->fill(['status' => 'rejected', 'decided_by_uuid' => $as ?? session('user'), 'decided_at' => now(), 'reason' => $why['reason'], 'comment' => trim($why['comment']), 'keeps_earlier' => $keeps])->save();
            PurchaseApproval::where('purchase_order_uuid', $order->uuid)->where('status', 'queued')->update(['status' => 'withdrawn']);
            foreach ($order->items as $item) {
                $item->approver_note = trim((string) data_get($why, "lines.{$item->uuid}")) ?: null;
                $item->isDirty('approver_note') && $item->save();
            }
            Purchasing::log($order, 'Rejected', 'status', ['reason' => $why['reason'], 'comment' => $step->comment, 'revision' => $step->revision, 'by' => $as]);
            if ($order->revision_state === 'awaiting') {
                Purchasing::undoRevision($order);
            } else {
                $order->fill(['status' => 'draft', 'rejected_at' => now()])->save();
            }
            self::answer($order, $step, 'rejected');

            return $order->fresh();
        });
    }

    /** @return array{0: PurchaseOrder, 1: PurchaseApproval} */
    private static function lock(PurchaseOrder $order, ?string $as): array
    {
        $order = PurchaseOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
        $step  = self::current($order) ?? throw new \RuntimeException("{$order->order_number} is not waiting for approval.");
        if ($step->expires_at?->isPast()) {
            throw new \RuntimeException('This request has expired. It has to be submitted again.');
        }
        if ($refusal = self::cannotDecide($as)) {
            throw new \RuntimeException($refusal);
        }

        return [$order, $step];
    }

    /** Take it back. */
    public static function withdraw(PurchaseOrder $order, string $status = 'withdrawn'): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $status) {
            $order = PurchaseOrder::whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            self::current($order) ?? throw new \RuntimeException("{$order->order_number} is not waiting for approval.");
            if ($status === 'withdrawn' && ($refusal = Access::refusal('update purchase-order'))) {
                throw new \RuntimeException($refusal);
            }
            PurchaseApproval::where('purchase_order_uuid', $order->uuid)->whereIn('status', ['waiting', 'queued'])->update(['status' => $status]);
            if ($order->revision_state === 'awaiting') {
                Purchasing::undoRevision($order, 'withdrawn' === $status ? 'rejected' : $status);
            } else {
                $order->fill(['status' => 'draft', 'submitted_at' => null])->save();
            }
            Purchasing::log($order, $status === 'expired' ? 'Approval request expired' : 'Withdrawn', 'status');

            return $order->fresh();
        });
    }

    public static function remind(PurchaseOrder $order): string
    {
        $step = self::current($order) ?? throw new \RuntimeException("{$order->order_number} is not waiting for approval.");
        self::tell($step, $order, true);
        $name = StockControl::person($step->approver_uuid)['name'] ?? 'The approver';
        Purchasing::log($order, 'Reminded', 'status', ['to' => $name]);

        return $name;
    }

    /** Requests nobody answered in time go back to Draft. Asked whenever the orders are read. */
    public static function expire(): void
    {
        $late = PurchaseApproval::where('company_uuid', session('company'))->where('status', 'waiting')->where('expires_at', '<', now())->pluck('purchase_order_uuid');
        foreach ($late->isEmpty() ? [] : PurchaseOrder::whereIn('uuid', $late)->get() as $order) {
            self::withdraw($order, 'expired');
        }
    }

    /* ── Telling people ─────────────────────────────────────────────────── */

    private static function tell(PurchaseApproval $step, PurchaseOrder $order, bool $again = false): void
    {
        self::send(User::where('uuid', $step->approver_uuid)->first(), fn () => new PurchaseApprovalRequested($order, $step, $again));
    }

    private static function answer(PurchaseOrder $order, ?PurchaseApproval $step, string $answer): void
    {
        self::send($step ? User::where('uuid', $step->requested_by_uuid)->where('uuid', '!=', $step->decided_by_uuid)->first() : null, fn () => new PurchaseDecided($order, $step, $answer));
    }

    /** No order waits on a message getting through. */
    private static function send(?User $person, callable $message): void
    {
        if (!$person || $person->uuid === session('user')) {
            return;
        }
        DB::afterCommit(function () use ($person, $message) {
            try {
                $person->notify($message());
            } catch (\Throwable $failed) {
                report($failed);
            }
        });
    }
}
