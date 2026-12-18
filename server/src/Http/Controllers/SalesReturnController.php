<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Support\SalesReturns;
use Fleetbase\Pallet\Support\Selling;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Http\Request;

/** Returns from customers: the list, making one, receiving, inspecting and crediting. */
class SalesReturnController extends Controller
{
    /** GET sales-returns?view&query&warehouse&method&sort&page&limit */
    public function index(Request $request)
    {
        $query = SalesReturns::only($this->listed($request), $request->input('view'));
        StockControl::sort($query, $request->input('sort'), ['number' => 'number', 'created_at' => 'created_at', 'due' => 'window_start'], '-created_at');

        return StockControl::page($request, $query->orderByDesc('id'), fn ($return) => SalesReturns::row($return));
    }

    private function listed(Request $request)
    {
        $query = SalesReturn::with(['salesOrder.customer'])->where('company_uuid', session('company'))->when($request->input('warehouse'), fn ($where, $warehouse) => $where->where('warehouse_uuid', $warehouse))->when($request->input('method_of'), fn ($where, $method) => $where->where('method', $method));
        if ($search = $request->input('query')) {
            $like = StockControl::like($search);
            $query->where(fn ($where) => $where->where('number', 'like', $like)->orWhere('credit_number', 'like', $like)->orWhere('public_id', 'like', $like)->orWhereIn('sales_order_uuid', SalesOrder::withOnly([])->where('order_number', 'like', $like)->orWhere('channel_reference', 'like', $like)->select('uuid'))
                ->orWhereIn('customer_uuid', \Illuminate\Support\Facades\DB::table('contacts')->where('company_uuid', session('company'))->where('name', 'like', $like)->select('uuid')));
        }

        return $query;
    }

    public function stats(Request $request)
    {
        return response()->json(collect(SalesReturns::VIEWS)->mapWithKeys(fn ($view) => [$view => SalesReturns::only($this->listed($request), $view)->count()]));
    }

    /** GET sales-returns/orders?query: shipped orders a return can be made for. */
    public function orders(Request $request)
    {
        $search = trim((string) $request->input('query'));
        $orders = SalesOrder::withOnly(['customer'])->where('company_uuid', session('company'))->whereHas('items', fn ($items) => $items->where('quantity_fulfilled', '>', 0))->when($search !== '', fn ($query) => $query->where(fn ($where) => $where->where('order_number', 'like', StockControl::like($search))->orWhere('channel_reference', 'like', StockControl::like($search))->orWhereIn('customer_uuid', \Illuminate\Support\Facades\DB::table('contacts')->where('company_uuid', session('company'))->where('name', 'like', StockControl::like($search))->select('uuid'))))->orderByDesc('id')->limit(12)->get();

        return response()->json($orders->map(fn ($order) => ['id' => $order->public_id, 'number' => $order->order_number, 'customer' => $order->customer?->name]));
    }

    /** GET sales-returns/order/{order}: the Returns tab */
    public function tab(string $order)
    {
        return response()->json(SalesReturns::tab(Selling::find($order)));
    }

    /** GET sales-returns/order/{order}/form */
    public function form(string $order)
    {
        return response()->json(SalesReturns::form(Selling::find($order)));
    }

    /** POST sales-returns/order/{order} */
    public function store(Request $request, string $order)
    {
        return StockControl::attempt(fn () => SalesReturns::show(SalesReturns::create(Selling::find($order), ['tell' => $request->boolean('tell')] + $request->only(['lines', 'method', 'window_start', 'window_end', 'warehouse_uuid', 'settle_as', 'fee_percent', 'files', 'note', 'carrier', 'tracking_number']))));
    }

    public function show(string $id)
    {
        $return = SalesReturns::find($id);

        return response()->json(SalesReturns::show($return) + ['targets' => SalesReturns::targets($return)]);
    }

    public function scan(Request $request, string $id)
    {
        return StockControl::attempt(fn () => SalesReturns::scan(SalesReturns::find($id), trim((string) $request->input('code'))));
    }

    public function receive(Request $request, string $id)
    {
        return $this->step($id, fn ($return) => SalesReturns::receive($return, $request->only(['lines', 'missing', 'extras', 'dock'])));
    }

    /** POST sales-returns/{id}/inspect { lines, note, post } */
    public function inspect(Request $request, string $id)
    {
        return $this->step($id, fn ($return) => SalesReturns::inspect($return, $request->only(['lines', 'note']), $request->boolean('post')));
    }

    /** POST sales-returns/{id}/figures { waived }: the credit with other fees, without keeping them. */
    public function figures(Request $request, string $id)
    {
        return response()->json(SalesReturns::figures(SalesReturns::find($id), (array) $request->input('waived', [])));
    }

    public function credit(Request $request, string $id)
    {
        return $this->step($id, fn ($return) => SalesReturns::credit($return, ['tell' => $request->boolean('tell')] + $request->only(['settle_as', 'waived'])));
    }

    public function cancel(string $id)
    {
        return $this->step($id, fn ($return) => SalesReturns::cancel($return));
    }

    /** GET sales-returns/{id}/pdf?number */
    public function pdf(Request $request, string $id)
    {
        $return = SalesReturns::find($id);

        try {
            $number = $request->input('number');
            $file   = SalesReturns::pdf($return, $number);

            return response($file, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . ($number ?: $return->number) . '.pdf"']);
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }

    /** POST sales-returns/{id}/label { account, service, parcels }: a return label from a connected carrier */
    public function label(Request $request, string $id)
    {
        return $this->step($id, fn ($return) => \Fleetbase\Pallet\Support\CarrierShipping::returnLabel($return, $request->only(['account', 'service', 'parcels'])));
    }

    /** POST sales-returns/{id}/label/void */
    public function voidLabel(string $id)
    {
        return $this->step($id, fn ($return) => \Fleetbase\Pallet\Support\CarrierShipping::voidReturnLabel($return));
    }

    /** GET sales-returns/{id}/label/{paper} */
    public function labelFile(string $id, string $paper)
    {
        try {
            $return = SalesReturns::find($id);
            $file   = \Fleetbase\Pallet\Support\CarrierShipping::file(\Fleetbase\Pallet\Support\CarrierShipping::document($paper, null, $return), $return->number);

            return response($file['content'], 200, ['Content-Type' => $file['type'], 'Content-Disposition' => 'inline; filename="' . $file['name'] . '"']);
        } catch (\RuntimeException $refused) {
            return response()->error($refused->getMessage(), 422);
        }
    }

    private function step(string $id, callable $do)
    {
        return StockControl::attempt(function () use ($id, $do) {
            $do(SalesReturns::find($id));
            $return = SalesReturns::find($id);

            return SalesReturns::show($return) + ['targets' => SalesReturns::targets($return)];
        });
    }
}
