<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Carriers\WebhookRequest;
use Fleetbase\Pallet\Support\CarrierAccounts;
use Fleetbase\Pallet\Support\CarrierTracking;
use Fleetbase\Pallet\Support\StockControl;
use Illuminate\Http\Request;

/**
 * The carriers that extensions brought and the organization's accounts with them. Everybody may read which are
 * connected; connecting, changing and removing one needs `update setting`. No answer carries a secret.
 */
class CarrierController extends Controller
{
    private const FIELDS = ['carrier', 'name', 'values', 'credentials_source', 'is_sandbox', 'is_enabled', 'is_default', 'warehouses', 'options'];

    /** GET carriers */
    public function index()
    {
        return response()->json(CarrierAccounts::page());
    }

    /** POST carriers/accounts { carrier, name, values, … } */
    public function store(Request $request)
    {
        return $this->saved(fn () => CarrierAccounts::save($request->only(self::FIELDS)));
    }

    /** PUT carriers/accounts/{id} */
    public function update(Request $request, string $id)
    {
        return $this->saved(fn () => CarrierAccounts::save(array_diff_key($request->only(self::FIELDS), ['carrier' => 1]), $id));
    }

    /** POST carriers/accounts/{id}/test */
    public function check(string $id)
    {
        return $this->saved(function () use ($id) {
            $account = CarrierAccounts::find($id);
            CarrierAccounts::test($account);

            return $account;
        });
    }

    /** DELETE carriers/accounts/{id} */
    public function destroy(string $id)
    {
        return StockControl::attempt(function () use ($id) {
            CarrierAccounts::remove($id);

            return CarrierAccounts::page();
        });
    }

    private function saved(callable $do)
    {
        return StockControl::attempt(fn () => ['account' => CarrierAccounts::shape($do()->refresh())] + CarrierAccounts::page());
    }

    /**
     * ANY pallet/carriers/{carrier}/webhook/{account}: where a carrier tells Pallet what happened. Nobody is signed
     * in: the account's driver checks the carrier's signature, and without one that matches nothing is changed.
     */
    public function webhook(Request $request, string $carrier, string $account)
    {
        $headers = collect($request->headers->all())->mapWithKeys(fn ($values, $name) => [strtolower($name) => implode(', ', (array) $values)])->all();
        [$status, $body] = CarrierTracking::webhook($carrier, $account, new WebhookRequest($request->method(), $headers, (string) $request->getContent(), $request->query(), $request->ip()));

        return is_array($body) ? response()->json($body, $status) : response((string) $body, $status);
    }
}
