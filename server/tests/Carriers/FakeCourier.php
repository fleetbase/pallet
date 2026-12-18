<?php

namespace Fleetbase\Pallet\Tests\Carriers;

use Fleetbase\Pallet\Carriers\Account;
use Fleetbase\Pallet\Carriers\Booking;
use Fleetbase\Pallet\Carriers\Capability;
use Fleetbase\Pallet\Carriers\CarrierProfile;
use Fleetbase\Pallet\Carriers\Field;
use Fleetbase\Pallet\Carriers\Rate;
use Fleetbase\Pallet\Carriers\Requirement;
use Fleetbase\Pallet\Carriers\ShipmentRequest;
use Fleetbase\Pallet\Carriers\TrackingStatus;

/**
 * A courier that exists only in tests: it sends a driver from the warehouse to the customer. No label; the booking
 * has a driver and a status. It shares the parcel carrier's static fields.
 */
class FakeCourier extends FakeParcelCarrier
{
    protected string $key  = 'test-courier';
    protected string $name = 'Test Courier';

    public function profile(): CarrierProfile
    {
        return new CarrierProfile(
            key: $this->key,
            name: $this->name,
            kind: CarrierProfile::COURIER,
            capabilities: [Capability::RATES, Capability::BOOK, Capability::CANCEL, Capability::TRACK, Capability::WEBHOOKS, Capability::PROOF],
            fields: [Field::text('account_number', 'API key')->required(), Field::secret('api_secret', 'API secret')->required()],
            services: [['code' => 'bike', 'name' => 'Motorcycle'], ['code' => 'van', 'name' => 'Van']],
            countries: ['SG', 'MY'],
            requires: [Requirement::TO_POINT, Requirement::TO_PHONE],
            hasSandbox: true,
        );
    }

    public function rates(Account $account, ShipmentRequest $request): array
    {
        $this->called('rates', $account, $request);

        return [new Rate('bike', 'Motorcycle', 1200, 'SGD', 'quotation-1', now()->addHours(2), null, true, now()->addMinutes(5), null, ['stops' => ['a', 'b']])];
    }

    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking
    {
        $this->called('book', $account, $request, $rate);

        return static::$bookings[$request->reference] ??= new Booking('ORD-' . strtoupper(substr(sha1($request->reference), 0, 8)), null, 'https://track.test/live/' . substr(sha1($request->reference), 0, 6), [], $rate->amount, $rate->currency, $rate->service, $rate->arrivesAt, TrackingStatus::PENDING, null, ['quotation' => $rate->id]);
    }
}
