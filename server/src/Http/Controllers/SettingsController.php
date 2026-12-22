<?php

namespace Fleetbase\Pallet\Http\Controllers;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Pallet\Models\InventoryReservation;
use Fleetbase\Pallet\Support\Access;
use Fleetbase\Pallet\Support\PalletSettings;
use Illuminate\Http\Request;

/**
 * Pallet settings for the company. Anyone can read them; changing them needs an
 * administrator, and the response says whether this user can.
 */
class SettingsController extends Controller
{
    public function show(Request $request)
    {
        return response()->json($this->payload($request));
    }

    public function update(Request $request)
    {
        if (!$this->canEdit($request)) {
            return response()->error(Access::refusal('update setting'), 403);
        }

        $hours = data_get($request->input('settings'), 'reservations.hold_expiry_hours');
        if ($hours !== null && $hours !== '' && ((int) $hours < 1 || (int) $hours > 24 * 90)) {
            return response()->error('Hold expiry must be between 1 hour and 90 days.', 422);
        }
        $tolerance = data_get($request->input('settings'), 'counts.tolerance');
        if ($tolerance !== null && ((float) $tolerance < 0 || (float) $tolerance > 100)) {
            return response()->error('Count tolerance is a percentage between 0 and 100.', 422);
        }

        $zone = data_get($request->input('settings'), 'general.timezone');
        if ($zone !== null && $zone !== '' && !in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return response()->error('Choose a time zone from the list.', 422);
        }
        foreach ((array) data_get($request->input('settings'), 'numbers', []) as $pattern) {
            if (!is_string($pattern) || trim($pattern) === '' || mb_strlen($pattern) > 60) {
                return response()->error('A number pattern cannot be empty or longer than 60 characters.', 422);
            }
        }

        PalletSettings::save((array) $request->input('settings', []));

        return response()->json($this->payload($request));
    }

    /** Gives the holds that are open and have no expiry the expiry now set. */
    public function applyHoldExpiry(Request $request)
    {
        if (!$this->canEdit($request)) {
            return response()->error(Access::refusal('update setting'), 403);
        }
        $hours = (int) PalletSettings::get('reservations.hold_expiry_hours');
        if ($hours < 1) {
            return response()->error('Set a hold expiry first.', 422);
        }
        $updated = InventoryReservation::where('company_uuid', session('company'))
            ->where('status', 'active')->whereNull('expires_at')
            ->update(['expires_at' => now()->addHours($hours)]);

        return response()->json(['updated' => $updated, 'expires_in_hours' => $hours]);
    }

    protected function payload(Request $request): array
    {
        $openWithoutExpiry = InventoryReservation::where('company_uuid', session('company'))->where('status', 'active')->whereNull('expires_at')->count();

        return [
            'settings'         => PalletSettings::all(),
            'defaults'         => PalletSettings::defaults(),
            'company_currency' => PalletSettings::companyCurrency(),
            'applied'          => PalletSettings::APPLIED,
            'can_edit'         => $this->canEdit($request),
            // what to tell somebody who may only read them
            'refusal'  => Access::refusal('update setting'),
            'counts'   => ['open_holds_without_expiry' => $openWithoutExpiry],
        ];
    }

    protected function canEdit(Request $request): bool
    {
        return Access::can('update setting');
    }
}
