<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\Discrepancy;
use Fleetbase\Pallet\Models\LandedAllocation;
use Fleetbase\Pallet\Models\LandedCost;
use Fleetbase\Pallet\Models\Receipt;
use Fleetbase\Pallet\Models\SupplierReturn;
use Fleetbase\Pallet\Notifications\ReceiptOverTolerance;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\LandedCosts;
use Fleetbase\Pallet\Support\PalletSettings;
use Fleetbase\Pallet\Support\PurchaseClosing;
use Fleetbase\Pallet\Support\Purchasing;
use Fleetbase\Pallet\Support\Receiving;
use Fleetbase\Pallet\Support\ReceivingSheet;
use Fleetbase\Pallet\Support\StockControl;
use Fleetbase\Pallet\Support\SupplierReturns;
use Illuminate\Http\Request;

/** What happens to a purchase order once it arrives: receipts, what was wrong, returns, landed costs, and ending it. */
class ReceivingController extends Controller
{
    /* ── The receiving sheet ────────────────────────────────────────────── */

    /** GET purchase-orders/{id}/receiving */
    public function sheet(string $id)
    {
        return response()->json(ReceivingSheet::show(Purchasing::find($id)));
    }

    /** GET purchase-orders/{id}/receiving/scan?code=&current=&note= */
    public function scan(Request $request, string $id)
    {
        return response()->json(ReceivingSheet::scan(Purchasing::find($id), (string) $request->input('code'), $request->input('current'), $request->boolean('note')));
    }

    /** POST purchase-orders/{id}/receiving/serials {serials: []} */
    public function serials(Request $request, string $id)
    {
        Purchasing::find($id);

        return response()->json(['serials' => ReceivingSheet::serials((array) $request->input('serials', []))]);
    }

    /** GET purchase-orders/{id}/receiving/places?item=&quantity=&lot=&expires= */
    public function places(Request $request, string $id)
    {
        $order = Purchasing::find($id);
        $item  = $order->items->firstWhere('uuid', $request->input('item')) ?? abort(404);

        return response()->json(ReceivingSheet::places($order, $item, (int) $request->input('quantity', 1), $request->input('lot'), $request->input('expires')));
    }

    /** POST purchase-orders/{id}/receiving/review: what posting would write. Writes nothing. */
    public function review(Request $request, string $id)
    {
        $order = Purchasing::find($id);

        return StockControl::attempt(fn () => Receiving::refusal($order) ? response()->error(Receiving::refusal($order), 422) : ReceivingSheet::review($order, $request->all()));
    }

    /** PUT purchase-orders/{id}/receiving: keep it and finish later. */
    public function draft(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['number' => Receiving::saveDraft(Purchasing::find($id), $request->all())->number]);
    }

    /** DELETE purchase-orders/{id}/receiving */
    public function discard(string $id)
    {
        Receiving::draftOf(Purchasing::find($id))?->delete();

        return response()->json(['status' => 'ok']);
    }

    /** POST purchase-orders/{id}/receiving/post */
    public function post(Request $request, string $id)
    {
        return StockControl::attempt(fn () => Receiving::row($receipt = Receiving::post(Purchasing::find($id), $request->all())) + ['labels' => count(ReceivingSheet::labels($receipt))]);
    }

    /** POST purchase-orders/{id}/receiving/ask: keep it, and ask somebody who may go over the tolerance. */
    public function ask(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $order   = Purchasing::find($id);
            $receipt = Receiving::saveDraft($order, $request->all());
            $asked   = ['item' => $request->input('item'), 'units' => (int) $request->input('units'), 'over' => (int) $request->input('over'), 'by' => session('user'), 'at' => now()->toIso8601String()];
            $receipt->fill(['draft' => array_merge((array) $receipt->draft, ['asked' => $asked])])->save();
            $people = Access::people(Receiving::ACCEPT_OVER)->where('uuid', '!=', session('user'));
            if ($people->isEmpty()) {
                throw new \RuntimeException('Nobody else has permission to accept over-receipts. An administrator can give it in IAM, or take fewer units.');
            }
            $item = $order->items->firstWhere('uuid', $asked['item']);
            try {
                $people->each(fn ($person) => $person->notify(new ReceiptOverTolerance($receipt, $item?->product?->name ?? 'A line', $asked['over'])));
            } catch (\Throwable $failed) {
                report($failed);
            }

            return ['number' => $receipt->number, 'people' => $people->pluck('name')->values()];
        });
    }

    /** GET purchase-orders/{id}/receiving/blind-list */
    public function blindList(string $id)
    {
        $order = Purchasing::find($id);

        return $this->paper(ReceivingSheet::blindList($order), "{$order->order_number} receiving list.pdf");
    }

    private function paper(string $content, string $name)
    {
        return response($content, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="' . $name . '"']);
    }

    /* ── Receipts ───────────────────────────────────────────────────────── */

    /** GET purchase-orders/{id}/receipts */
    public function receipts(string $id)
    {
        $order = Purchasing::find($id);

        return response()->json(['currency' => PalletSettings::currency(), 'receipts' => Receipt::where('purchase_order_uuid', $order->uuid)->orderByDesc('id')->get()->map(fn ($receipt) => Receiving::row($receipt))->all()]);
    }

    private function receiptOf(string $id): Receipt
    {
        return SupplierReturns::find($id, Receipt::class);
    }

    /** GET receipts/{receipt} */
    public function receipt(string $receipt)
    {
        return response()->json(Receiving::show($this->receiptOf($receipt)));
    }

    /** GET receipts/{receipt}/labels */
    public function labels(string $receipt)
    {
        return response()->json(['labels' => ReceivingSheet::labels($this->receiptOf($receipt)), 'size' => PalletSettings::get('labels.product_label')]);
    }

    /** POST receipts/{receipt}/reverse {reason} */
    public function reverse(Request $request, string $receipt)
    {
        return StockControl::attempt(fn () => Receiving::row(Receiving::reverse($this->receiptOf($receipt), (string) $request->input('reason'))));
    }

    /* ── Discrepancies and returns ──────────────────────────────────────── */

    /** GET purchase-orders/{id}/discrepancies */
    public function discrepancies(string $id)
    {
        return response()->json(SupplierReturns::discrepancies(Purchasing::find($id)) + ['reasons' => array_values((array) PalletSettings::get('receiving.damage_reasons'))]);
    }

    /** POST purchase-orders/{id}/discrepancies {type, item, quantity, reason, billed_price, files} */
    public function report(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['number' => SupplierReturns::report(Purchasing::find($id), $request->all())->number]);
    }

    /** POST discrepancies/{discrepancy}/resolve {how, note} */
    public function resolve(Request $request, string $discrepancy)
    {
        return StockControl::attempt(fn () => ['status' => SupplierReturns::resolve(SupplierReturns::find($discrepancy, Discrepancy::class), (string) $request->input('how'), $request->input('note'))->status]);
    }

    /** GET purchase-orders/{id}/returnable */
    public function returnable(string $id)
    {
        return response()->json(SupplierReturns::returnable(Purchasing::find($id)));
    }

    /** POST purchase-orders/{id}/returns {rma_number, ship_by, pickup_at, settle_as, lines, is_draft, return} */
    public function saveReturn(Request $request, string $id)
    {
        return StockControl::attempt(fn () => SupplierReturns::row(SupplierReturns::save(Purchasing::find($id), $request->all(), !$request->boolean('is_draft'), $request->input('return') ? SupplierReturns::find($request->input('return'), SupplierReturn::class) : null)));
    }

    /** GET supplier-returns/{return} */
    public function showReturn(string $return)
    {
        return response()->json(SupplierReturns::row(SupplierReturns::find($return, SupplierReturn::class)->load(['lines.product', 'supplier', 'purchaseOrder'])));
    }

    /** POST supplier-returns/{return}/{step} with step ship, credit or cancel */
    public function stepReturn(Request $request, string $return, string $step)
    {
        $record = SupplierReturns::find($return, SupplierReturn::class);

        return StockControl::attempt(fn () => SupplierReturns::row(match ($step) {
            'ship'   => SupplierReturns::ship($record, $request->all()),
            'credit' => SupplierReturns::credit($record, $request->all()),
            default  => SupplierReturns::cancel($record),
        }));
    }

    /** GET supplier-returns/{return}/note */
    public function returnNote(string $return)
    {
        $record = SupplierReturns::find($return, SupplierReturn::class)->load(['lines.product', 'supplier', 'purchaseOrder']);

        return $this->paper(ReceivingSheet::pdf('supplier-return', ['return' => SupplierReturns::row($record), 'address' => \Fleetbase\Pallet\Support\PurchaseDocument::address($record->supplier)]), "{$record->number}.pdf");
    }

    /* ── Landed costs ───────────────────────────────────────────────────── */

    /** GET purchase-orders/{id}/costs */
    public function costs(string $id)
    {
        return response()->json(LandedCosts::show(Purchasing::find($id)));
    }

    /** POST purchase-orders/{id}/costs/preview {costs} */
    public function previewCosts(Request $request, string $id)
    {
        return response()->json(LandedCosts::preview(Purchasing::find($id), (array) $request->input('costs', [])) + ['taxes' => array_values((array) PalletSettings::get('purchasing.taxes', [])), 'default_by' => PalletSettings::get('receiving.landed_by', 'value')]);
    }

    /** POST purchase-orders/{id}/costs {costs} */
    public function postCosts(Request $request, string $id)
    {
        return StockControl::attempt(function () use ($request, $id) {
            $made = LandedCosts::post(Purchasing::find($id), (array) $request->input('costs', []));

            return ['amount' => $made->sum('amount'), 'products' => LandedAllocation::whereIn('landed_cost_uuid', $made->pluck('uuid'))->where('to_stock', '>', 0)->distinct()->count('product_uuid')];
        });
    }

    /** POST landed-costs/{cost}/reverse */
    public function reverseCost(string $cost)
    {
        return StockControl::attempt(fn () => ['status' => LandedCosts::reverse(SupplierReturns::find($cost, LandedCost::class))->status]);
    }

    /* ── Ending the order ───────────────────────────────────────────────── */

    /** GET purchase-orders/{id}/closing */
    public function closing(string $id)
    {
        return response()->json(PurchaseClosing::show(Purchasing::find($id)));
    }

    /** POST purchase-orders/{id}/close {reason} */
    public function close(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['status' => PurchaseClosing::close(Purchasing::find($id), $request->all())->status]);
    }

    /** POST purchase-orders/{id}/reopen {reason} */
    public function reopen(Request $request, string $id)
    {
        return StockControl::attempt(fn () => ['status' => PurchaseClosing::reopen(Purchasing::find($id), $request->input('reason'))->status]);
    }
}
