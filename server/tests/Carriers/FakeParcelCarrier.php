<?php

namespace Fleetbase\Pallet\Tests\Carriers;

use Fleetbase\Pallet\Carriers\Account;
use Fleetbase\Pallet\Carriers\Address;
use Fleetbase\Pallet\Carriers\AddressCheck;
use Fleetbase\Pallet\Carriers\BaseCarrier;
use Fleetbase\Pallet\Carriers\Booking;
use Fleetbase\Pallet\Carriers\Capability;
use Fleetbase\Pallet\Carriers\CarrierException;
use Fleetbase\Pallet\Carriers\CarrierProfile;
use Fleetbase\Pallet\Carriers\Field;
use Fleetbase\Pallet\Carriers\Label;
use Fleetbase\Pallet\Carriers\Pickup;
use Fleetbase\Pallet\Carriers\Rate;
use Fleetbase\Pallet\Carriers\Requirement;
use Fleetbase\Pallet\Carriers\SharedCredentials;
use Fleetbase\Pallet\Carriers\ShipmentRequest;
use Fleetbase\Pallet\Carriers\Tracking;
use Fleetbase\Pallet\Carriers\TrackingEvent;
use Fleetbase\Pallet\Carriers\TrackingStatus;
use Fleetbase\Pallet\Carriers\WebhookRequest;
use Fleetbase\Pallet\Carriers\WebhookResult;
use Illuminate\Support\Carbon;

/**
 * A parcel carrier that exists only in tests: it takes parcels with weights, gives a label and a tracking number
 * each, and answers from what a test put in its static fields. It calls nobody.
 *
 * It is also the smallest complete driver there is: copy it to start a real one (see docs/carriers.md).
 */
class FakeParcelCarrier extends BaseCarrier
{
    /** Every call, as [method, account id, …]: what a test asserts was (not) asked. */
    public static array $calls = [];
    /** Bookings made, by the request's reference: asking twice gives the first one back. */
    public static array $bookings = [];
    /** method → CarrierException to throw from it. */
    public static array $fails = [];
    /** What `track()` answers next. */
    public static ?Tracking $tracking = null;
    /** Credentials another product keeps, by company. */
    public static array $shared = [];
    /** True: `find()` answers a booking it keeps under the reference, as a carrier that can be asked by it. */
    public static bool $finds = false;
    /** What `connected()` throws: a notice for "connected, but". */
    public static ?\Throwable $says = null;

    protected string $key  = 'test-parcel';
    protected string $name = 'Test Parcel';

    public static function reset(): void
    {
        static::$calls = static::$bookings = static::$fails = static::$shared = [];
        static::$tracking = static::$says = null;
        static::$finds    = false;
    }

    public function profile(): CarrierProfile
    {
        return new CarrierProfile(
            key: $this->key,
            name: $this->name,
            kind: CarrierProfile::PARCEL,
            capabilities: [Capability::RATES, Capability::BOOK, Capability::LABELS, Capability::CANCEL, Capability::TRACK, Capability::WEBHOOKS, Capability::RETURNS, Capability::PICKUP, Capability::PICKUP_CANCEL, Capability::ADDRESS, Capability::CUSTOMS, Capability::MULTI_PARCEL],
            fields: [
                Field::text('account_number', 'Account number')->required()->placeholder('123456789'),
                Field::secret('api_secret', 'API secret')->required(),
                Field::select('region', 'Region', ['eu' => 'Europe', 'ap' => 'Asia Pacific'])->default('eu'),
                Field::toggle('saturday', 'Deliver on Saturdays'),
            ],
            services: [['code' => 'express', 'name' => 'Express'], ['code' => 'economy', 'name' => 'Economy']],
            requires: [Requirement::PARCEL_WEIGHT, Requirement::TO_POSTCODE],
            labelFormats: [Label::PDF, Label::ZPL],
            labelSizes: ['4x6', ['code' => 'A4', 'name' => 'A4 sheet']],
            hasSandbox: true,
            description: 'A carrier for tests.',
        );
    }

    protected function called(string $method, Account $account, mixed ...$with): void
    {
        static::$calls[] = [$method, $account->id, ...$with];
        if ($fail = static::$fails[$method] ?? static::$fails["{$method}:{$account->id}"] ?? null) {
            throw $fail;
        }
    }

    public function test(Account $account): ?string
    {
        $this->called('test', $account);
        if ($account->credential('api_secret') !== 'right') {
            throw CarrierException::credentials('The API secret is not right.');
        }

        return 'Account ' . $account->credential('account_number') . ($account->isSandbox ? ' · test mode' : '');
    }

    public function connected(Account $account): void
    {
        $this->called('connected', $account, $account->webhookUrl);
        if (static::$says) {
            throw static::$says;
        }
    }

    public function find(Account $account, string $reference): ?Booking
    {
        $this->called('find', $account, $reference);

        return static::$finds ? (static::$bookings[$reference] ?? null) : null;
    }

    public function disconnected(Account $account): void
    {
        static::$calls[] = ['disconnected', $account->id];
    }

    public function sharedCredentials(string $companyUuid): array
    {
        return array_map(fn (array $one) => new SharedCredentials($one['id'], $one['label'], $one['credentials'], $one['sandbox'] ?? false), static::$shared[$companyUuid] ?? []);
    }

    public function rates(Account $account, ShipmentRequest $request): array
    {
        $this->called('rates', $account, $request);
        $kilos = (int) ceil((float) $request->weight());

        return [
            new Rate('express', 'Express', 1500 + 100 * $kilos, 'EUR', 'q-express', now()->addDay(), 1, true, null, null, ['quoted_for' => $request->reference]),
            new Rate('economy', 'Economy', 700 + 50 * $kilos, 'EUR', 'q-economy', null, 4),
        ];
    }

    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking
    {
        $this->called('book', $account, $request, $rate);
        // the request's reference is the idempotency key: the same booking comes back
        return static::$bookings[$request->reference] ??= new Booking(
            reference: 'BK-' . strtoupper(substr(sha1($request->reference), 0, 8)),
            trackingNumber: 'TRK' . strtoupper(substr(sha1($request->reference), 0, 10)),
            labels: array_map(fn ($parcel) => new Label($request->labelFormat ?? Label::PDF, "label of {$parcel->reference}", null, $parcel->reference, 'TRK-' . $parcel->reference . '-' . strtoupper(substr(sha1($request->reference), 0, 6))), $request->parcels),
            amount: $rate->amount,
            currency: $rate->currency,
            service: $rate->service,
            arrivesAt: $rate->arrivesAt,
            meta: ['shipment_id' => 'carrier-internal-1'],
        );
    }

    public function cancel(Account $account, Booking $booking): void
    {
        $this->called('cancel', $account, $booking->reference);
    }

    public function track(Account $account, Booking $booking): Tracking
    {
        $this->called('track', $account, $booking->reference);

        return static::$tracking ?? new Tracking(TrackingStatus::PENDING);
    }

    public function webhook(Account $account, WebhookRequest $request): WebhookResult
    {
        if (!hash_equals(hash_hmac('sha256', $request->body, (string) $account->credential('api_secret')), (string) $request->header('X-Test-Signature'))) {
            throw CarrierException::signature();
        }
        if ($challenge = $request->json('challenge')) {
            return WebhookResult::answer(['challenge' => $challenge]);
        }

        return WebhookResult::updates(array_map(fn (array $one) => new Tracking(
            $one['status'],
            [new TrackingEvent($one['status'], $one['text'], Carbon::parse($one['at']), $one['code'] ?? null, $one['location'] ?? null, null, $one['id'] ?? null)],
            reference: $one['reference'] ?? null,
            trackingNumber: $one['tracking_number'] ?? null,
            proof: $one['proof'] ?? null,
        ), (array) $request->json('events', [])));
    }

    public function returnLabel(Account $account, ShipmentRequest $request, ?string $service = null): Booking
    {
        $this->called('returnLabel', $account, $request, $service);

        return new Booking('RT-' . strtoupper(substr(sha1($request->reference), 0, 8)), 'RTN' . strtoupper(substr(sha1($request->reference), 0, 10)), null, [new Label(Label::PDF, 'return label', null, $request->parcels[0]->reference)], 900, 'EUR', $service);
    }

    public function schedulePickup(Account $account, Address $from, array $bookings, Carbon $readyFrom, Carbon $readyUntil, ?string $note = null): Pickup
    {
        $this->called('schedulePickup', $account, count($bookings), $bookings[0]->request ?? null);

        return new Pickup('PU-1', $readyFrom, $readyUntil);
    }

    public function cancelPickup(Account $account, Pickup $pickup, Booking $booking): void
    {
        $this->called('cancelPickup', $account, $pickup->reference, $booking->reference);
    }

    public function validateAddress(Account $account, Address $address): AddressCheck
    {
        return new AddressCheck((bool) $address->postcode, $address->postcode ? [] : ['There is no postcode.']);
    }

    public function trackingUrl(string $trackingNumber, ?Account $account = null): ?string
    {
        return "https://track.test/{$trackingNumber}";
    }
}
