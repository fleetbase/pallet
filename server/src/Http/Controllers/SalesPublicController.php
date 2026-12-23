<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesOrderItem;
use Fleetbase\Pallet\Support\Backorders;
use Fleetbase\Pallet\Support\Selling;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The page a customer answers about a substitute on, without signing in. The link's token is the only way in; nothing changes until the form on it is sent. */
class SalesPublicController extends Controller
{
    /** GET sales-substitutes/{token} */
    public function show(string $token)
    {
        return $this->about($token, fn ($order, $item) => $this->page('open', $order, $item));
    }

    /** POST sales-substitutes/{token} { answer: yes|no } */
    public function answer(Request $request, string $token)
    {
        return $this->about($token, function ($order, $item) use ($request) {
            $isYes = $request->input('answer') === 'yes';
            $page  = fn ($state, $error = null, $status = 200) => $this->page($state, $order, $item, $error, $status);
            try {
                if (!$isYes && $request->input('answer') !== 'no') {
                    return $page('open');
                }
                $isYes ? Backorders::agree($order, $item, 'link') : Backorders::takeBack($order, $item, 'declined');
            } catch (\Illuminate\Database\QueryException $broken) {
                throw $broken;
            } catch (\RuntimeException $refused) {
                return $page('open', $refused->getMessage(), 422);
            }

            return $page($isYes ? 'agreed' : 'declined');
        });
    }

    /** Runs as the order's company for this one request, and leaves the visitor's session as it was. */
    private function about(string $token, callable $answer)
    {
        $item  = strlen($token) >= 40 ? SalesOrderItem::with(['product', 'variant'])->where('decision->substitute->token', $token)->where('decision->substitute->status', 'asked')->first() : null;
        $order = $item ? SalesOrder::where('uuid', $item->sales_order_uuid)->first() : null;
        if (!$order) {
            return $this->gone();
        }
        $was = session()->only(['company', 'user']);
        session()->forget('user');
        session(['company' => $order->company_uuid]);
        try {
            Backorders::expire();

            return SalesOrderItem::where('uuid', $item->uuid)->exists() ? $answer($order, $item) : $this->gone();
        } finally {
            session()->forget(['company', 'user']);
            session($was);
        }
    }

    private function page(string $state, SalesOrder $order, SalesOrderItem $item, ?string $error = null, int $status = 200)
    {
        return $this->render(['state' => $state, 'error' => $error, 'number' => $order->order_number, 'company' => DB::table('companies')->where('uuid', $order->company_uuid)->value('name'), 'units' => data_get($item->decision, 'substitute.original.units'), 'original' => data_get($item->decision, 'substitute.original.name'), 'offer' => Selling::line($item)['name']], $status);
    }

    private function gone()
    {
        return $this->render(['state' => 'gone', 'error' => null], 404);
    }

    private function render(array $with, int $status)
    {
        return response(view()->file(__DIR__ . '/../../../resources/views/sales-substitute.blade.php', $with)->render(), $status)->header('X-Robots-Tag', 'noindex')->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }
}
