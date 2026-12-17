<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\PurchaseApproval;
use Fleetbase\Pallet\Models\PurchaseOrder;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\PurchaseApprovals;
use Fleetbase\Pallet\Support\PurchaseDocument;
use Fleetbase\Pallet\Support\PurchaseMail;
use Fleetbase\Pallet\Support\Purchasing;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Http\Request;

/**
 * The two pages a link in an email opens without signing in: a supplier confirming an order,
 * and an approver deciding one. The link's token is the only way in, and each is good for one
 * order. Both show the order and change nothing until the form on them is sent.
 */
class PurchasePublicController extends Controller
{
    /** GET purchase-confirmations/{token} */
    public function order(string $token)
    {
        return $this->about($token, function (PurchaseOrder $order) {
            $isOpen = Purchasing::isWithSupplier($order);
            if ($isOpen && !$order->confirmed_at && !\Fleetbase\Pallet\Models\Audit::where('auditable_uuid', $order->uuid)->where('action', 'Opened')->exists()) {
                Purchasing::log($order, 'Opened', 'emails', ['from_supplier' => true, 'name' => data_get($order->contact, 'name')]);
            }

            return $this->page('confirm', $order, ['isOpen' => $isOpen, 'isDone' => (bool) $order->confirmed_at]);
        });
    }

    /** POST purchase-confirmations/{token} */
    public function confirm(Request $request, string $token)
    {
        return $this->about($token, function (PurchaseOrder $order) use ($request) {
            if ($order->confirmed_at) {
                return $this->page('confirm', $order, ['isOpen' => true, 'isDone' => true]);
            }
            try {
                $lines = collect((array) $request->input('quantity', []))->map(fn ($units, $uuid) => ['uuid' => $uuid, 'quantity' => (int) $units, 'date' => strtotime((string) $request->input("date.{$uuid}")) ? $request->input("date.{$uuid}") : null])->values()->all();
                $order = PurchaseMail::confirm($order, ['reference' => mb_substr((string) $request->input('reference'), 0, 190), 'expected_at' => strtotime((string) $request->input('expected_at')) ? $request->input('expected_at') : null, 'lines' => $lines], true);
            } catch (\RuntimeException $refused) {
                return $this->page('confirm', $order, ['isOpen' => true, 'isDone' => false, 'error' => $refused->getMessage()], 422);
            }

            return $this->page('confirm', $order, ['isOpen' => true, 'isDone' => true]);
        });
    }

    private function about(string $token, callable $answer)
    {
        $order = strlen($token) >= 40 ? PurchaseOrder::where('confirm_token', $token)->first() : null;

        // the supplier sees nothing of a revision before it is sent to them
        return $order ? $this->within($order->company_uuid, fn () => $order->revision_state ? $this->changing($order) : $answer($order)) : $this->gone();
    }

    /** GET purchase-approvals/{token} */
    public function approval(string $token)
    {
        return $this->decision($token, fn ($order, $step) => $this->page('approve', $order, ['step' => $step]));
    }

    /** POST purchase-approvals/{token} { answer, reason, comment } */
    public function decide(Request $request, string $token)
    {
        return $this->decision($token, function ($order, $step) use ($request) {
            try {
                if ($step->status !== 'waiting') {
                    throw new \RuntimeException('This was decided already.');
                }
                $order = $request->input('answer') === 'approve'
                    ? PurchaseApprovals::approve($order, $request->input('comment'), (string) $step->approver_uuid)
                    : PurchaseApprovals::reject($order, ['reason' => $request->input('reason', 'other'), 'comment' => (string) $request->input('comment')], (string) $step->approver_uuid);
            } catch (\RuntimeException $refused) {
                return $this->page('approve', $order, ['step' => $step, 'error' => $refused->getMessage()], 422);
            }

            return $this->page('approve', $order, ['step' => $step->fresh()]);
        });
    }

    private function decision(string $token, callable $answer)
    {
        $step  = strlen($token) >= 40 ? PurchaseApproval::where('token', $token)->first() : null;
        $order = $step?->purchaseOrder;

        return $order ? $this->within($order->company_uuid, fn () => PalletSettings::get('purchasing.approval.by_email') ? $answer($order, $step) : $this->gone()) : $this->gone();
    }

    /** Reads and writes as the order's company for this one request, and leaves the visitor's session as it was. */
    private function within(string $company, callable $answer)
    {
        $was = session()->only(['company', 'user']);
        session()->forget('user');
        session(['company' => $company]);
        try {
            return $answer();
        } finally {
            session()->forget(['company', 'user']);
            session($was);
        }
    }

    private function page(string $kind, PurchaseOrder $order, array $with, int $status = 200)
    {
        $order->loadMissing('items.product');

        return response(view()->file(__DIR__ . '/../../../resources/views/purchase-public.blade.php', $with + ['kind' => $kind, 'order' => $order, 'paper' => PurchaseDocument::paper($order), 'asker' => isset($with['step']) ? StockControl::person($with['step']->requested_by_uuid)['name'] ?? null : null, 'reasons' => PurchaseApprovals::REASONS, 'error' => null])->render(), $status)
            ->header('X-Robots-Tag', 'noindex')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    private function changing(PurchaseOrder $order)
    {
        return response(view()->file(__DIR__ . '/../../../resources/views/purchase-public.blade.php', ['kind' => 'changing', 'paper' => ['number' => $order->order_number], 'error' => null])->render())->header('X-Robots-Tag', 'noindex')->header('Cache-Control', 'no-store');
    }

    private function gone()
    {
        return response(view()->file(__DIR__ . '/../../../resources/views/purchase-public.blade.php', ['kind' => 'gone', 'error' => null])->render(), 404);
    }
}
