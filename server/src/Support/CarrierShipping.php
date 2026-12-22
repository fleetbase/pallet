<?php

namespace Fleetbase\Pallet\Support;

use Fleetbase\Carriers\Address;
use Fleetbase\Carriers\Booking;
use Fleetbase\Carriers\Capability;
use Fleetbase\Carriers\CarrierException;
use Fleetbase\Carriers\CarrierProfile;
use Fleetbase\Carriers\Carriers;
use Fleetbase\Carriers\Label;
use Fleetbase\Carriers\Parcel;
use Fleetbase\Carriers\ParcelItem;
use Fleetbase\Carriers\Rate;
use Fleetbase\Carriers\Requirement;
use Fleetbase\Carriers\ShipmentRequest;
use Fleetbase\Carriers\TrackingStatus;
use Fleetbase\Models\CarrierAccount;
use Fleetbase\Models\Company;
use Fleetbase\Pallet\Models\CarrierDocument;
use Fleetbase\Pallet\Models\Package;
use Fleetbase\Pallet\Models\SalesOrder;
use Fleetbase\Pallet\Models\SalesReturn;
use Fleetbase\Pallet\Models\Shipment;
use Fleetbase\Pallet\Models\Warehouse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Shipping with a carrier that an extension brought: what every connected account would charge, booking the one
 * somebody chose, its labels, calling it off, a pickup, and a label for goods that come back.
 *
 * Pallet asks; the carrier's driver answers; what it answered is kept on the shipment. A carrier is never called
 * inside a database transaction, and a carrier that fails or is slow only fails itself: the others are still
 * listed, and a carrier and tracking number can always be typed by hand.
 */
class CarrierShipping
{
    /** A list of rates can be booked from for this long. */
    public const QUOTE_MINUTES = 30;

    private const TYPES = [Label::PDF => 'application/pdf', Label::PNG => 'image/png', Label::ZPL => 'text/plain'];

    /* ── What is asked ────────────────────────────────────────────────── */

    public static function origin(?Warehouse $warehouse): Address
    {
        $place = $warehouse?->place;
        $point = $warehouse ? Warehouses::point($warehouse) : null;
        $zone  = $warehouse?->timezone ?: PalletSettings::get('general.timezone') ?: ($point ? Warehouses::timezoneAt($point['lat'], $point['lng'], $place?->country) : null);

        return Address::fromArray([
            'name'    => $warehouse?->name, 'company' => Company::where('uuid', $warehouse?->company_uuid ?? session('company'))->value('name'), 'line1' => $place?->street1, 'line2' => $place?->street2, 'city' => $place?->city, 'state' => $place?->province, 'postcode' => $place?->postal_code,
            'country' => $place?->country, 'phone' => $place?->phone, 'lat' => $point['lat'] ?? null, 'lng' => $point['lng'] ?? null, 'timezone' => $zone,
        ]);
    }

    public static function destination(SalesOrder $order): Address
    {
        $to      = (array) $order->ship_to;
        $contact = Backorders::contact($order) ?? [];

        return Address::fromArray([
            'name'  => $to['name'] ?? $contact['name'] ?? $order->customer?->name, 'company' => $order->customer?->name, 'line1' => $to['line'] ?? null, 'line2' => $to['line2'] ?? null, 'city' => $to['city'] ?? null, 'state' => $to['state'] ?? null, 'postcode' => $to['postcode'] ?? null, 'country' => $to['country'] ?? null,
            'phone' => $to['phone'] ?? $contact['phone'] ?? null, 'email' => $to['email'] ?? $contact['email'] ?? null, 'lat' => $to['lat'] ?? null, 'lng' => $to['lng'] ?? null,
        ]);
    }

    /** A carton as a carrier gets it, with what is in it and what that is worth. */
    public static function parcel(Package $package, SalesOrder $order): Parcel
    {
        $lines = $order->items->keyBy('uuid');
        $items = $package->items->map(function ($item) use ($lines, $order) {
            $line = $lines[$item->sales_order_item_uuid] ?? $order->items->first(fn ($one) => $one->product_uuid === $item->product_uuid && $one->variant_uuid === $item->variant_uuid);

            return new ParcelItem(Fulfilment::thing($item->product, $item->variant)['name'], (int) $item->quantity, $item->variant?->sku ?: $item->product?->sku, $line ? (int) round((float) $line->unit_price) : null, Fulfilment::kilos($item->product, $item->variant), self::customs($item->product, 'hs_code'), self::customs($item->product, 'country_of_origin'), self::customs($item->product, 'customs_description'));
        })->values()->all();

        return new Parcel("CTN-{$package->number}", $package->weight === null ? null : (float) $package->weight, $package->length, $package->width, $package->height, (int) array_sum(array_map(fn (ParcelItem $item) => (int) $item->unitValue * $item->quantity, $items)), implode(', ', array_unique(array_map(fn (ParcelItem $item) => $item->name, $items))) ?: null, $items);
    }

    /** What a product says of itself for customs: its HS code, where it was made, what the goods are. */
    private static function customs($product, string $key): ?string
    {
        return trim((string) data_get($product?->meta, $key)) ?: null;
    }

    /** Who pays the duties and why it leaves, for a request that crosses a border; nothing inside one country. */
    private static function border(Address $from, Address $to, array $data): array
    {
        if (!$from->country || !$to->country || strtoupper($from->country) === strtoupper($to->country)) {
            return [null, null];
        }
        $one = fn (string $key, array $of, string $else) => in_array($said = is_string($data[$key] ?? null) ? ($key === 'incoterm' ? strtoupper($data[$key]) : strtolower($data[$key])) : null, $of, true) ? $said : $else;

        return [$one('incoterm', ShipmentRequest::INCOTERMS, 'DAP'), $one('export_reason', ShipmentRequest::EXPORT_REASONS, 'sale')];
    }

    /**
     * @param Collection<int, Package>                                                                                                                   $packages
     * @param array{ship_on?: ?string, insured?: mixed, service?: ?string, window_start?: ?string, window_end?: ?string, pod?: ?string, options?: array} $data
     *                                                                                                                                                             `options` is by carrier key: a driver gets only what its own form asked (`options[its key]`)
     */
    public static function request(SalesOrder $order, Collection $packages, CarrierAccount $account, CarrierProfile $profile, array $data, string $reference): ShipmentRequest
    {
        $order->loadMissing(['items', 'customer', 'warehouse.place']);
        $packages               = \Illuminate\Database\Eloquent\Collection::make($packages->all())->loadMissing(['items.product', 'items.variant']);
        $at                     = fn (string $key) => empty($data[$key]) ? null : Carbon::parse($data[$key]);
        [$from, $to]            = [self::origin($order->warehouse), self::destination($order)];
        [$incoterm, $exporting] = self::border($from, $to, $data);

        return new ShipmentRequest(
            $reference, (string) ($order->order_number ?: $order->public_id), $from, $to, $packages->map(fn (Package $package) => self::parcel($package, $order))->values()->all(), $order->currency ?: PalletSettings::currency(),
            $at('ship_on') ?? now(), is_numeric($data['insured'] ?? null) && (float) $data['insured'] > 0 ? (int) round((float) $data['insured']) : null, ($data['service'] ?? null) ?: data_get($account->options, 'default_service'), data_get($account->options, 'label_format') ?: ($profile->labelFormats[0] ?? null), data_get($account->options, 'label_size') ?: ($profile->sizeCodes()[0] ?? null),
            $at('window_start'), $at('window_end'), in_array($data['pod'] ?? null, ['photo', 'signature'], true) ? $data['pod'] : null, trim((string) $order->customer_note) ?: null, false, (array) data_get($data, "options.{$profile->key}", []), $incoterm, $exporting,
        );
    }

    /**
     * What a carrier would need and does not have, each as a sentence that says where to add it. Empty: it can be asked.
     *
     * @return string[]
     */
    public static function missing(CarrierProfile $profile, ShipmentRequest $request): array
    {
        $from  = $request->isReturn ? 'The customer’s address' : (($request->from->name ?: 'The warehouse') . '’s address');
        $to    = $request->isReturn ? (($request->to->name ?: 'The warehouse') . '’s address') : 'The ship-to address';
        $fix   = fn (bool $isCustomer) => $isCustomer ? 'Add it on the order.' : 'Add it to the warehouse.';
        $needs = fn (string $one) => in_array($one, $profile->requires, true);
        $said  = [];
        if (!$request->parcels) {
            return ['There is no parcel to send.'];
        }
        foreach ([[$request->from, $from, $request->isReturn], [$request->to, $to, !$request->isReturn]] as [$address, $name, $isCustomer]) {
            if (!$address->line1 || !$address->country) {
                $said[] = "{$name} has no " . (!$address->line1 ? 'street' : 'country') . '. ' . $fix($isCustomer);
            }
        }
        if ($said) {
            return $said;
        }
        if (!$profile->serves($request->from->country)) {
            $said[] = "{$profile->name} does not collect in {$request->from->country}.";
        }
        if ($request->isInternational() && !$profile->can(Capability::CUSTOMS)) {
            $said[] = "{$profile->name} does not carry from {$request->from->country} to {$request->to->country}.";
        }
        if (count($request->parcels) > 1 && !$profile->can(Capability::MULTI_PARCEL)) {
            $said[] = "{$profile->name} takes one parcel a booking, and this shipment has " . count($request->parcels) . '. Ship the cartons one at a time.';
        }
        $weightless = array_map(fn (Parcel $parcel) => $parcel->reference, array_filter($request->parcels, fn (Parcel $parcel) => !($parcel->weight > 0)));
        $sizeless   = array_map(fn (Parcel $parcel) => $parcel->reference, array_filter($request->parcels, fn (Parcel $parcel) => !$parcel->hasDimensions()));
        $where      = $request->isReturn ? 'Give it here.' : 'Add it at the pack station.';
        if ($needs(Requirement::PARCEL_WEIGHT) && $weightless) {
            $said[] = implode(', ', $weightless) . (count($weightless) > 1 ? ' have' : ' has') . " no weight. {$where}";
        }
        if ($needs(Requirement::PARCEL_DIMENSIONS) && $sizeless) {
            $said[] = implode(', ', $sizeless) . (count($sizeless) > 1 ? ' have' : ' has') . " no length, width and height. {$where}";
        }
        $checks = [
            Requirement::FROM_POSTCODE => [$request->from, 'postcode', 'postcode', $from, $request->isReturn], Requirement::FROM_CITY => [$request->from, 'city', 'city', $from, $request->isReturn], Requirement::FROM_PHONE => [$request->from, 'phone', 'phone number', $from, $request->isReturn],
            Requirement::TO_CITY       => [$request->to, 'city', 'city', $to, !$request->isReturn], Requirement::TO_POSTCODE => [$request->to, 'postcode', 'postcode', $to, !$request->isReturn],
            Requirement::TO_PHONE      => [$request->to, 'phone', 'phone number', $to, !$request->isReturn], Requirement::TO_EMAIL => [$request->to, 'email', 'email address', $to, !$request->isReturn],
        ];
        foreach ($checks as $requirement => [$address, $key, $word, $name, $isCustomer]) {
            if ($needs($requirement) && !$address->{$key}) {
                $said[] = "{$name} has no {$word}. " . ($isCustomer && in_array($key, ['phone', 'email'], true) ? 'Add it to the order’s contact.' : $fix($isCustomer));
            }
        }
        foreach ([Requirement::FROM_POINT => [$request->from, $from, $request->isReturn], Requirement::TO_POINT => [$request->to, $to, !$request->isReturn]] as $requirement => [$address, $name, $isCustomer]) {
            if ($needs($requirement) && !$address->hasPoint()) {
                $said[] = "{$name} is not on the map. " . ($isCustomer ? 'Choose it from the address search on the order.' : 'Set it in the warehouse’s address.');
            }
        }

        return $said;
    }

    /* ── Rates ────────────────────────────────────────────────────────── */

    /** The accounts the ship sheet can ask, without asking any yet. */
    public static function forSheet(SalesOrder $order): array
    {
        return [
            'installed' => count(Carriers::all()), 'is_abroad' => self::isAbroad($order),
            'accounts'  => CarrierAccounts::usable($order->warehouse_uuid, Capability::BOOK)->map(fn (CarrierAccount $account) => self::named($account))->values()->all(),
        ];
    }

    /** The order leaves the warehouse's country, so a carrier is told who pays the duties and why it is exported. */
    public static function isAbroad(SalesOrder $order): bool
    {
        [$from, $to] = [strtoupper((string) $order->warehouse?->place?->country), strtoupper((string) data_get($order->ship_to, 'country'))];

        return $from !== '' && $to !== '' && $from !== $to;
    }

    private static function named(CarrierAccount $account): array
    {
        $profile = Carriers::get($account->carrier)?->profile();

        return ['id' => $account->public_id, 'name' => $account->name, 'carrier_key' => $account->carrier, 'carrier' => $profile?->name ?? $account->carrier, 'kind' => $profile?->kind, 'logo' => $profile?->logo, 'is_default' => (bool) $account->is_default, 'is_sandbox' => (bool) $account->is_sandbox, 'has_rates' => (bool) $profile?->can(Capability::RATES), 'has_labels' => (bool) $profile?->can(Capability::LABELS)];
    }

    /**
     * Asks the connected accounts what they would charge. One that fails says so in `failures` and the rest are
     * listed all the same. With `account`, only that one is asked: the screen asks each on its own, so a slow
     * carrier holds nobody up.
     *
     * @param Collection<int, Package>                                                                                                                   $packages
     * @param array{account?: ?string, ship_on?: ?string, insured?: mixed, window_start?: ?string, window_end?: ?string, pod?: ?string, options?: array} $data
     *
     * @return array{rates: array, failures: array, asked: int}
     */
    public static function rates(SalesOrder $order, Collection $packages, array $data = []): array
    {
        Fulfilment::allow('ship sales-order');
        if ($packages->isEmpty()) {
            throw new \RuntimeException('Choose at least one carton.');
        }
        $accounts = CarrierAccounts::usable($order->warehouse_uuid, Capability::BOOK)->when(!empty($data['account']), fn ($all) => $all->filter(fn ($account) => in_array($data['account'], [$account->public_id, $account->uuid], true))->values());
        if (!empty($data['account']) && $accounts->isEmpty()) {
            throw new \RuntimeException('That carrier account is not connected for this warehouse any more.');
        }
        $rates    = [];
        $failures = [];
        foreach ($accounts as $account) {
            $driver  = CarrierAccounts::driver($account);
            $profile = $driver->profile();
            $fail    = function (string $kind, string $message) use (&$failures, $account) { $failures[] = ['account' => self::named($account), 'kind' => $kind, 'message' => $message]; };
            try {
                $request = self::request($order, $packages, $account, $profile, $data, 'quote-' . $order->uuid);
                if ($missing = self::missing($profile, $request)) {
                    $fail('missing', implode(' ', $missing));
                    continue;
                }
                // a carrier without rates is booked at what it charges afterwards, with the account's service
                $found = $profile->can(Capability::RATES) ? $driver->rates(CarrierAccounts::context($account, $profile), $request) : [self::unpriced($profile, $request)];
                if (!$found) {
                    $fail('none', "{$profile->name} has no service for this shipment.");
                }
                foreach ($found as $rate) {
                    $rates[] = self::quote($order, $packages, $account, $profile, $rate, $data);
                }
            } catch (CarrierException $refused) {
                $refused->kind === CarrierException::CREDENTIALS && CarrierAccounts::mark($account, 'failed', $refused->getMessage());
                $fail($refused->kind, $refused->getMessage());
            } catch (\Throwable $failed) {
                report($failed);
                $fail('error', "{$profile->name} could not be reached.");
            }
        }
        usort($rates, fn ($one, $other) => [$one['price'] === null ? 1 : 0, $one['price'], $one['arrives_at'] ?? '9'] <=> [$other['price'] === null ? 1 : 0, $other['price'], $other['arrives_at'] ?? '9']);

        return ['rates' => $rates, 'failures' => $failures, 'asked' => $accounts->count()];
    }

    private static function unpriced(CarrierProfile $profile, ShipmentRequest $request): Rate
    {
        $service = $request->service ?: ($profile->services[0]['code'] ?? 'standard');

        return new Rate($service, $profile->serviceName($service) ?? 'Standard', 0, $request->currency, null, null, null, $profile->can(Capability::TRACK), null, null, ['is_unpriced' => true]);
    }

    /** Keeps a rate on the server until somebody books it, and gives what the screen may see of it. */
    private static function quote(SalesOrder $order, Collection $packages, CarrierAccount $account, CarrierProfile $profile, Rate $rate, array $data): array
    {
        $id         = 'rate_' . Str::lower(Str::random(20));
        $isUnpriced = (bool) ($rate->meta['is_unpriced'] ?? false);
        $arrives    = $rate->arrivesAt ?? ($rate->transitDays !== null ? Carbon::parse($data['ship_on'] ?? now())->addDays($rate->transitDays) : null);
        Cache::put(self::key($id), [
            'account' => $account->uuid, 'order' => $order->uuid, 'packages' => $packages->pluck('uuid')->sort()->values()->all(), 'rate' => $rate->toArray(), 'arrives_at' => $arrives?->toIso8601String(),
            'asked'   => array_intersect_key($data, array_flip(['insured', 'window_start', 'window_end', 'pod', 'options', 'ship_on', 'incoterm', 'export_reason'])),
        ], now()->addMinutes(self::QUOTE_MINUTES));

        return [
            'id'         => $id, 'account' => ['id' => $account->public_id, 'name' => $account->name], 'service' => $rate->service, 'service_name' => $rate->serviceName, 'price' => $isUnpriced ? null : $rate->amount, 'currency' => strtoupper($rate->currency), 'arrives_at' => $arrives?->toIso8601String(), 'transit_days' => $rate->transitDays,
            'is_tracked' => $rate->isTracked, 'note' => $rate->note, 'expires_at' => $rate->expiresAt?->toIso8601String(), 'is_late' => (bool) ($arrives && $order->expected_delivery_at && $arrives->copy()->startOfDay()->gt(Carbon::parse($order->expected_delivery_at)->startOfDay())),
        ] + array_diff_key(self::named($account), ['id' => 1, 'name' => 1]);
    }

    private static function key(string $id): string
    {
        return 'pallet:carrier-rate:' . session('company') . ':' . $id;
    }

    /**
     * The rate somebody chose, as it was quoted: its price is never taken from the browser.
     *
     * @param Collection<int, Package> $packages the cartons it is booked for
     */
    public static function chosen(string $id, SalesOrder $order, Collection $packages): array
    {
        $kept = Cache::get(self::key($id));
        if (!is_array($kept) || $kept['order'] !== $order->uuid) {
            throw new \RuntimeException('These rates are out of date. Get rates again and choose one.');
        }
        if ($kept['packages'] !== $packages->pluck('uuid')->sort()->values()->all()) {
            throw new \RuntimeException('The cartons changed since these rates were given. Get rates again.');
        }
        $rate = Rate::fromArray($kept['rate']);
        if ($rate->expiresAt?->isPast()) {
            throw new \RuntimeException('This rate has run out. Get rates again.');
        }
        $account = CarrierAccount::where('company_uuid', $order->company_uuid)->where('uuid', $kept['account'])->where('is_enabled', true)->get()->first(fn (CarrierAccount $one) => $one->isOnFor(CarrierAccounts::MODULE)) ?? throw new \RuntimeException('The carrier account of this rate is not connected any more. Get rates again.');
        $profile = CarrierAccounts::driver($account)->profile();

        return ['account' => $account, 'profile' => $profile, 'rate' => $rate, 'arrives_at' => $kept['arrives_at'] ?? null, 'asked' => (array) ($kept['asked'] ?? [])];
    }

    /** What a new shipment keeps of the rate it is to be booked at. */
    public static function fields(array $chosen): array
    {
        /** @var Rate $rate */
        $rate       = $chosen['rate'];
        $isUnpriced = (bool) ($rate->meta['is_unpriced'] ?? false);

        return [
            'carrier'      => $chosen['profile']->name, 'service' => $rate->serviceName, 'price' => $isUnpriced ? null : $rate->amount, 'currency' => strtoupper($rate->currency), 'carrier_key' => $chosen['profile']->key, 'carrier_account_uuid' => $chosen['account']->uuid, 'carrier_kind' => $chosen['profile']->kind, 'carrier_state' => 'booking',
            'carrier_data' => ['rate' => $rate->toArray(), 'asked' => $chosen['asked']],
        ];
    }

    /* ── Booking ──────────────────────────────────────────────────────── */

    private static function account(Shipment $shipment): CarrierAccount
    {
        return CarrierAccount::where('company_uuid', $shipment->company_uuid)->where('uuid', $shipment->carrier_account_uuid)->first() ?? throw new \RuntimeException("The carrier account {$shipment->number} was booked with has been removed. Follow it with {$shipment->carrier} directly.");
    }

    /**
     * The booking of a shipment as its driver made it, for `track()`, `cancel()` and a pickup. `$isWhole` adds the
     * request it would be booked with today (its parcels, the addresses): a pickup needs their weights and sizes.
     */
    public static function booking(Shipment $shipment, bool $isWhole = false): Booking
    {
        $data = (array) $shipment->carrier_data;

        return new Booking((string) $shipment->carrier_reference, $shipment->tracking_number, $shipment->tracking_url, [], $shipment->price === null ? null : (int) round($shipment->price), $shipment->currency, data_get($data, 'rate.service'), $shipment->expected_at, $shipment->carrier_status ?: TrackingStatus::PENDING, data_get($data, 'driver'), (array) data_get($data, 'meta', []) + ['tracking_numbers' => (array) data_get($data, 'tracking_numbers', [])], (array) data_get($data, 'parcels', []), $isWhole ? rescue(fn () => self::asked($shipment)[0], null, false) : null);
    }

    /**
     * What a shipment's carrier is asked: the request, and the rate it keeps.
     *
     * @return array{0: ShipmentRequest, 1: Rate, 2: CarrierAccount, 3: \Fleetbase\Carriers\CarrierDriver, 4: CarrierProfile}
     */
    private static function asked(Shipment $shipment): array
    {
        $account = self::account($shipment);
        $driver  = CarrierAccounts::driver($account);
        $profile = $driver->profile();
        $data    = (array) $shipment->carrier_data;
        $rate    = Rate::fromArray((array) $data['rate']);

        return [self::request($shipment->salesOrder, Package::where('shipment_uuid', $shipment->uuid)->orderBy('number')->get(), $account, $profile, ['service' => $rate->service, 'ship_on' => $shipment->ship_on, 'insured' => $shipment->insured] + (array) ($data['asked'] ?? []), $shipment->uuid . ((int) data_get($data, 'attempt') ? '-' . (int) $data['attempt'] : '')), $rate, $account, $driver, $profile];
    }

    /** A booking the carrier was asked for and never answered: nobody knows whether it took it. */
    public static function isUnanswered(Shipment $shipment): bool
    {
        return $shipment->carrier_state === 'booking' && !$shipment->carrier_reference && (bool) data_get($shipment->carrier_data, 'unanswered_at');
    }

    /**
     * Books a shipment with the carrier at the rate it keeps. Doing it again changes nothing once it is booked, and
     * the carrier gets the shipment's own id each time, so a booking that was cut off half way is found, not doubled.
     *
     * A carrier that refuses throws a RuntimeException. One that does not answer throws a {@see CarrierUnanswered}:
     * it may have taken the shipment, so the shipment remembers it, and the next try first asks the driver's
     * `find()` for a booking under the same reference and only books when there is none.
     */
    public static function book(Shipment $shipment): Shipment
    {
        Fulfilment::allow('ship sales-order');
        if ($shipment->carrier_reference && $shipment->carrier_state === 'booked') {
            return $shipment;
        }
        if (!$shipment->carrier_key || !data_get($shipment->carrier_data, 'rate') || in_array($shipment->status, ['cancelled', 'delivered'], true)) {
            throw new \RuntimeException("{$shipment->number} has no rate to book.");
        }
        [$request, $rate, $account, $driver, $profile] = self::asked($shipment);
        $data                                          = (array) $shipment->carrier_data;
        if ($missing = self::missing($profile, $request)) {
            throw new \RuntimeException(implode(' ', $missing));
        }
        $unanswered = function (?\Throwable $why) use ($shipment, $profile, $data) {
            $shipment->forceFill(['carrier_data' => array_merge($data, ['unanswered_at' => data_get($data, 'unanswered_at') ?: now()->toIso8601String(), 'unanswered' => (int) data_get($data, 'unanswered') + 1])])->save();

            return new CarrierUnanswered("{$profile->name} did not answer, so it is not known whether it took {$shipment->number}. Nothing has left stock and the shipment waits. Book it again from the shipment: {$profile->name} is asked under the same reference, so it is not booked twice. If it keeps failing, look in {$profile->name}’s own account before shipping another way.", 0, $why);
        };
        try {
            $context = CarrierAccounts::context($account, $profile);
            // a booking nobody answered may be there: a carrier that can be asked says so, and it is not made again
            $booking = (self::isUnanswered($shipment) ? $driver->find($context, $request->reference) : null) ?? $driver->book($context, $request, $rate);
        } catch (CarrierException $refused) {
            $refused->kind === CarrierException::CREDENTIALS && CarrierAccounts::mark($account, 'failed', $refused->getMessage());
            if ($refused->kind === CarrierException::UNAVAILABLE) {
                throw $unanswered($refused);
            }
            throw new \RuntimeException("{$profile->name}: {$refused->getMessage()}", 0, $refused);
        } catch (\Throwable $failed) {
            report($failed);
            throw $unanswered($failed);
        }
        $data     = array_diff_key($data, ['unanswered_at' => 1, 'unanswered' => 1]);
        $numbers  = $booking->trackingNumbers();
        $tracking = $booking->trackingNumber ?? ($numbers[0] ?? null);
        DB::transaction(function () use ($shipment, $booking, $rate, $numbers, $tracking, $driver, $account, $profile, $data) {
            $shipment->fill([
                'carrier_reference' => $booking->reference, 'carrier_state' => 'booked', 'carrier_status' => $booking->status, 'carrier_status_at' => now(), 'tracking_number' => $tracking, 'tracking_url' => $booking->trackingUrl ?? ($tracking ? $driver->trackingUrl($tracking, CarrierAccounts::context($account, $profile)) : null),
                'service'           => $profile->serviceName($booking->service) ?? $shipment->service, 'price' => $booking->amount ?? (($rate->meta['is_unpriced'] ?? false) ? $shipment->price : $rate->amount), 'currency' => strtoupper($booking->currency ?? $rate->currency), 'expected_at' => CarrierTracking::local($booking->arrivesAt) ?? $shipment->expected_at,
                'carrier_data'      => array_merge($data, ['tracking_numbers' => $numbers, 'parcels' => $booking->parcels, 'driver' => CarrierTracking::person($booking->driver), 'meta' => $booking->meta, 'booked_at' => now()->toIso8601String(), 'booked_by' => session('user')]), 'meta' => array_merge((array) $shipment->meta, ['is_bought' => true]),
            ])->save();
            self::keep($booking->labels, $shipment);
            foreach ($booking->parcels ? Package::where('shipment_uuid', $shipment->uuid)->get() : [] as $carton) {
                // a carrier whose label is one file for every parcel names their numbers here
                ($number = $booking->parcels["CTN-{$carton->number}"] ?? null) && $carton->update(['meta' => array_merge((array) $carton->meta, ['tracking_number' => (string) $number])]);
            }
            CarrierTracking::note($shipment, $booking->status, $profile->isCourier() ? "Booked with {$profile->name}" : "Label made by {$profile->name}", 'booking');
            Selling::log($shipment->salesOrder, 'Carrier booked', 'status', array_filter(['shipment' => $shipment->number, 'carrier' => $profile->name, 'service' => $shipment->service, 'tracking' => $tracking, 'price' => $shipment->price, 'currency' => $shipment->currency, 'account' => $account->name]));
        });
        Shipping::tell($shipment->refresh(), 'booked');

        return $shipment;
    }

    /**
     * Keeps papers of a shipment that came after the booking (a proof of delivery with a tracking answer), each
     * once: the same paper given again with every answer is not kept again.
     *
     * @param Label[] $papers
     */
    public static function keepNew(array $papers, Shipment $shipment): int
    {
        $print = fn (string $kind, string $format, ?string $parcel, ?string $url, ?string $encoded) => sha1(implode('|', [$kind, $format, $parcel, $url, $encoded === null ? '' : sha1($encoded)]));
        $known = CarrierDocument::where('shipment_uuid', $shipment->uuid)->get(['kind', 'format', 'parcel', 'url', 'content'])->map(fn ($paper) => $print((string) $paper->kind, (string) $paper->format, $paper->parcel, $paper->url, $paper->content))->flip();
        $new   = [];
        foreach ($papers as $paper) {
            if (!$paper instanceof Label || isset($known[$key = $print($paper->kind, $paper->format, $paper->parcel, $paper->url, $paper->content === null ? null : base64_encode($paper->content))])) {
                continue;
            }
            $known[$key] = true;
            $new[]       = $paper;
        }
        self::keep($new, $shipment);

        return count($new);
    }

    /** @param Label[] $labels */
    private static function keep(array $labels, ?Shipment $shipment, ?SalesReturn $return = null): void
    {
        $cartons = $shipment ? Package::where('shipment_uuid', $shipment->uuid)->get()->keyBy(fn ($package) => "CTN-{$package->number}") : collect();
        foreach ($labels as $label) {
            $carton = $label->parcel ? ($cartons[$label->parcel] ?? null) : null;
            CarrierDocument::create([
                'company_uuid' => $shipment?->company_uuid ?? $return?->company_uuid, 'shipment_uuid' => $shipment?->uuid, 'sales_return_uuid' => $return?->uuid, 'package_uuid' => $carton?->uuid, 'carrier' => $shipment?->carrier_key ?? data_get($return?->meta, 'carrier_key'), 'kind' => $label->kind, 'format' => $label->format,
                'parcel'       => $label->parcel, 'tracking_number' => $label->trackingNumber, 'url' => $label->url, 'content' => $label->content === null ? null : base64_encode($label->content),
            ]);
            $carton && $label->trackingNumber && $carton->update(['meta' => array_merge((array) $carton->meta, ['tracking_number' => $label->trackingNumber])]);
        }
    }

    /**
     * Books a shipment that is there already: one whose booking was cut off, one whose booking was called off, or
     * one whose carrier was typed by hand. With `rate`, at that rate; without, at the one it keeps.
     *
     * @param array{rate?: ?string} $data
     */
    public static function bookAgain(Shipment $shipment, array $data = []): Shipment
    {
        Fulfilment::allow('ship sales-order');
        if ($why = self::bookRefusal($shipment)) {
            throw new \RuntimeException($why);
        }
        if (!empty($data['rate']) && self::isUnanswered($shipment) && ($found = self::found($shipment))) {
            // the first carrier took it after all: that booking stands, and another rate would be a second one
            $data = [];
        }
        if (!empty($data['rate'])) {
            $chosen                            = self::chosen((string) $data['rate'], $shipment->salesOrder, Package::where('shipment_uuid', $shipment->uuid)->get());
            $fields                            = self::fields($chosen);
            $fields['carrier_data']['attempt'] = (int) data_get($shipment->carrier_data, 'attempt') + ($shipment->carrier_reference ? 1 : 0);
            $shipment->fill($fields + ['carrier_reference' => null, 'carrier_status' => null, 'tracking_number' => null, 'tracking_url' => null, 'expected_at' => $chosen['arrives_at'] ? Carbon::parse($chosen['arrives_at']) : $shipment->expected_at])->save();
        }
        $shipment = self::book($shipment);

        return $shipment->post_at === 'now' && !$shipment->posted_at && $shipment->status === 'waiting' ? Shipping::post($shipment) : $shipment;
    }

    /** Asks the carrier of a booking nobody answered whether it has it. Null: it has not, cannot be asked, or did not answer again. */
    private static function found(Shipment $shipment): ?Booking
    {
        return rescue(function () use ($shipment) {
            [$request, , $account, $driver, $profile] = self::asked($shipment);

            return $driver->find(CarrierAccounts::context($account, $profile), $request->reference);
        }, null, false);
    }

    /** Why a shipment cannot be booked with a carrier now, or null. */
    public static function bookRefusal(Shipment $shipment): ?string
    {
        return match (true) {
            $shipment->method !== 'carrier'                                           => "{$shipment->number} does not go with a carrier.",
            in_array($shipment->status, ['cancelled', 'delivered'], true)             => "{$shipment->number} is " . ($shipment->status === 'cancelled' ? 'cancelled.' : 'delivered.'),
            $shipment->carrier_reference && $shipment->carrier_state === 'booked'     => "{$shipment->number} is booked with {$shipment->carrier} already. Void that booking first.",
            default                                                                   => Fulfilment::refusal('ship sales-order'),
        };
    }

    /* ── Calling it off ───────────────────────────────────────────────── */

    public static function isBooked(Shipment $shipment): bool
    {
        return (bool) $shipment->carrier_reference && $shipment->carrier_state === 'booked';
    }

    public static function voidRefusal(Shipment $shipment): ?string
    {
        return match (true) {
            !self::isBooked($shipment)                                                                      => "{$shipment->number} has no booking with a carrier.",
            $shipment->delivered_at !== null || $shipment->carrier_status === TrackingStatus::DELIVERED     => "{$shipment->number} was delivered.",
            default                                                                                         => Fulfilment::refusal('ship sales-order'),
        };
    }

    /**
     * Calls a booking off with the carrier, or (`$isDone`) records that somebody did so with the carrier directly.
     * What happens to the shipment follows from where it stands: one that has not left is cancelled and its cartons
     * wait packed; one that left a moment ago is undone; one that left longer ago stays, to be booked again.
     *
     * @return array{shipment: Shipment, then: 'cancelled'|'undone'|'kept', pickup_left?: string} `pickup_left`: a collection the carrier still has, to cancel with it directly
     */
    public static function void(Shipment $shipment, bool $isDone = false): array
    {
        Fulfilment::allow('ship sales-order');
        if ($why = self::voidRefusal($shipment)) {
            throw new \RuntimeException($why);
        }
        $name   = (string) $shipment->carrier;
        $driver = Carriers::get($shipment->carrier_key);
        if (!$isDone) {
            if (!$driver || !$driver->profile()->can(Capability::CANCEL)) {
                throw new \RuntimeException($driver ? "{$name} does not cancel bookings from here. Cancel it with {$name}, then say here that it was cancelled." : "The extension for {$name} is not installed any more. Cancel it with {$name}, then say here that it was cancelled.");
            }
            try {
                $account = self::account($shipment);
                $driver->cancel(CarrierAccounts::context($account), self::booking($shipment));
            } catch (CarrierException $refused) {
                throw new \RuntimeException("{$name}: {$refused->getMessage()}", 0, $refused);
            } catch (\Throwable $failed) {
                report($failed);
                throw new \RuntimeException("{$name} could not be reached, so the booking stands. Try again.", 0, $failed);
            }
        }
        // its collection goes with it, where the carrier lets one be taken back; a carrier that will not keeps the void
        $pickup = self::kept($shipment);
        $left   = null;
        if ($pickup) {
            try {
                self::pickupRefusal($shipment) === null ? $driver->cancelPickup(CarrierAccounts::context(self::account($shipment)), $pickup, self::booking($shipment, true)) : $left = $pickup->reference;
            } catch (\Throwable $failed) {
                $failed instanceof CarrierException || report($failed);
                $left = $pickup->reference;
            }
        }
        DB::transaction(function () use ($shipment, $name, $isDone, $pickup, $left) {
            $shipment->fill(['carrier_state' => 'voided', 'carrier_status' => TrackingStatus::CANCELLED, 'carrier_status_at' => now(), 'meta' => array_merge((array) $shipment->meta, ['is_bought' => false]), 'carrier_data' => array_merge(array_diff_key((array) $shipment->carrier_data, ['pickup' => 1, 'voided_by' => 1]), $left ? ['pickup_left' => $left] : [])])->save();
            $pickup && Selling::log($shipment->salesOrder, $left ? 'Carrier pickup still booked' : 'Carrier pickup cancelled', 'status', ['shipment' => $shipment->number, 'carrier' => $name, 'reference' => $pickup->reference], $left ? "Cancel collection {$left} with {$name} directly." : null);
            // a voided label must not be printed again
            CarrierDocument::where('shipment_uuid', $shipment->uuid)->delete();
            CarrierTracking::note($shipment, TrackingStatus::CANCELLED, $isDone ? "Cancelled with {$name} directly" : 'Booking voided', 'booking');
            Selling::log($shipment->salesOrder, 'Carrier booking voided', 'status', ['shipment' => $shipment->number, 'carrier' => $name, 'tracking' => $shipment->tracking_number, 'by_hand' => $isDone]);
        });
        Shipping::tell($shipment->refresh(), 'voided');
        $also = $left ? ['pickup_left' => $left] : [];
        if (!$shipment->posted_at) {
            return ['shipment' => Shipping::cancel($shipment), 'then' => 'cancelled'] + $also;
        }

        return (Shipping::undoRefusal($shipment) === null ? ['shipment' => Shipping::undo($shipment), 'then' => 'undone'] : ['shipment' => $shipment, 'then' => 'kept']) + $also;
    }

    /* ── A pickup ─────────────────────────────────────────────────────── */

    /** @param array{from?: ?string, until?: ?string, note?: ?string} $data */
    public static function pickup(Shipment $shipment, array $data): Shipment
    {
        Fulfilment::allow('ship sales-order');
        $driver = Carriers::get($shipment->carrier_key);
        if (!self::isBooked($shipment) || !$driver?->profile()->can(Capability::PICKUP)) {
            throw new \RuntimeException("{$shipment->carrier} does not collect on request for {$shipment->number}.");
        }
        $from  = empty($data['from']) ? null : Carbon::parse($data['from']);
        $until = empty($data['until']) ? null : Carbon::parse($data['until']);
        if (!$from || !$until || $until->lte($from)) {
            throw new \RuntimeException('Say from when until when the parcels can be collected.');
        }
        try {
            $pickup = $driver->schedulePickup(CarrierAccounts::context(self::account($shipment)), self::origin($shipment->warehouse), [self::booking($shipment, true)], $from, $until, trim((string) ($data['note'] ?? '')) ?: null);
        } catch (CarrierException $refused) {
            throw new \RuntimeException("{$shipment->carrier}: {$refused->getMessage()}", 0, $refused);
        } catch (\RuntimeException $stopped) {
            throw $stopped;
        } catch (\Throwable $failed) {
            report($failed);
            throw new \RuntimeException("{$shipment->carrier} could not be reached, so no collection was booked. Try again.", 0, $failed);
        }
        $shipment->update(['carrier_data' => array_merge((array) $shipment->carrier_data, ['pickup' => ['reference' => $pickup->reference, 'from' => ($pickup->from ?? $from)->toIso8601String(), 'until' => ($pickup->until ?? $until)->toIso8601String(), 'note' => $pickup->note]])]);
        Selling::log($shipment->salesOrder, 'Carrier pickup booked', 'status', ['shipment' => $shipment->number, 'carrier' => $shipment->carrier, 'reference' => $pickup->reference]);

        return $shipment;
    }

    /** The collection a shipment keeps, as its driver gave it. */
    private static function kept(Shipment $shipment): ?\Fleetbase\Carriers\Pickup
    {
        $pickup = (array) data_get($shipment->carrier_data, 'pickup');

        return empty($pickup['reference']) ? null : new \Fleetbase\Carriers\Pickup((string) $pickup['reference'], empty($pickup['from']) ? null : Carbon::parse($pickup['from']), empty($pickup['until']) ? null : Carbon::parse($pickup['until']), $pickup['note'] ?? null);
    }

    public static function pickupRefusal(Shipment $shipment): ?string
    {
        $driver = Carriers::get($shipment->carrier_key);

        return match (true) {
            !self::kept($shipment)                                       => "{$shipment->number} has no collection booked.",
            !$driver?->profile()->can(Capability::PICKUP_CANCEL)         => "{$shipment->carrier} does not cancel collections from here. Cancel it with {$shipment->carrier}.",
            default                                                      => Fulfilment::refusal('ship sales-order'),
        };
    }

    /** Takes a shipment's collection back with the carrier. The booking itself stands. */
    public static function cancelPickup(Shipment $shipment): Shipment
    {
        Fulfilment::allow('ship sales-order');
        if ($why = self::pickupRefusal($shipment)) {
            throw new \RuntimeException($why);
        }
        $pickup = self::kept($shipment);
        try {
            Carriers::get($shipment->carrier_key)->cancelPickup(CarrierAccounts::context(self::account($shipment)), $pickup, self::booking($shipment, true));
        } catch (CarrierException $refused) {
            throw new \RuntimeException("{$shipment->carrier}: {$refused->getMessage()}", 0, $refused);
        } catch (\RuntimeException $stopped) {
            throw $stopped;
        } catch (\Throwable $failed) {
            report($failed);
            throw new \RuntimeException("{$shipment->carrier} could not be reached, so the collection stands. Try again.", 0, $failed);
        }
        $shipment->update(['carrier_data' => array_diff_key((array) $shipment->carrier_data, ['pickup' => 1])]);
        Selling::log($shipment->salesOrder, 'Carrier pickup cancelled', 'status', ['shipment' => $shipment->number, 'carrier' => $shipment->carrier, 'reference' => $pickup->reference]);

        return $shipment;
    }

    /* ── Papers ───────────────────────────────────────────────────────── */

    public static function documents(?Shipment $shipment, ?SalesReturn $return = null): array
    {
        if (!CarrierAccounts::ready()) {
            return [];
        }

        return CarrierDocument::query()->when($shipment, fn ($query) => $query->where('shipment_uuid', $shipment->uuid), fn ($query) => $query->where('sales_return_uuid', $return?->uuid))->orderBy('id')->get(['uuid', 'public_id', 'kind', 'format', 'parcel', 'tracking_number', 'url', 'package_uuid'])
            ->map(fn ($paper) => ['id' => $paper->public_id, 'kind' => $paper->kind, 'format' => $paper->format, 'parcel' => $paper->parcel, 'tracking_number' => $paper->tracking_number, 'url' => $paper->url])->values()->all();
    }

    /** One paper of a shipment or a return, with its file. */
    public static function document(string $id, ?Shipment $shipment, ?SalesReturn $return = null): CarrierDocument
    {
        return CarrierDocument::where('company_uuid', session('company'))->when($shipment, fn ($query) => $query->where('shipment_uuid', $shipment->uuid), fn ($query) => $query->where('sales_return_uuid', $return?->uuid))->where(fn ($where) => $where->where('public_id', $id)->orWhere('uuid', $id))->firstOrFail();
    }

    /** @return array{name: string, type: string, content: string} */
    public static function file(CarrierDocument $paper, string $number): array
    {
        if ($paper->content === null) {
            throw new \RuntimeException('The carrier keeps this label itself. Open its link.');
        }
        $paper->package_uuid && Package::where('uuid', $paper->package_uuid)->whereNull('label_printed_at')->update(['label_printed_at' => now()]);

        return ['name' => implode('-', array_filter([$number, $paper->parcel, $paper->kind === Label::LABEL ? 'label' : $paper->kind])) . '.' . $paper->format, 'type' => self::TYPES[$paper->format] ?? 'application/octet-stream', 'content' => (string) base64_decode($paper->content)];
    }

    /** Sends a label that is ZPL to one of the organization's label printers. */
    public static function printLabel(CarrierDocument $paper, string $printer): array
    {
        if ($paper->format !== Label::ZPL || $paper->content === null) {
            throw new \RuntimeException('Only a ZPL label goes to a label printer. Open this one and print it from there.');
        }
        $to   = Printers::find($printer);
        $sent = Printers::send($to, (string) base64_decode($paper->content));
        $paper->package_uuid && Package::where('uuid', $paper->package_uuid)->update(['label_printed_at' => now()]);

        return ['printer' => $to['name'], 'at' => "{$to['host']}:{$to['port']}", 'bytes' => $sent, 'labels' => 1];
    }

    /* ── Returns ──────────────────────────────────────────────────────── */

    /** What a return shows of its label, and which accounts could make one. */
    public static function ofReturn(SalesReturn $return): array
    {
        $kept    = (array) data_get($return->meta, 'carrier_label');
        $isOpen  = $return->status === 'expected';
        $profile = Carriers::get($kept['carrier_key'] ?? null)?->profile();

        return [
            'label'    => $kept ? array_diff_key($kept, ['meta' => 1, 'account_uuid' => 1]) + ['documents' => self::documents(null, $return), 'can_void' => $isOpen && empty($kept['voided_at']) && (bool) $profile?->can(Capability::CANCEL)] : null,
            'accounts' => $isOpen && (!$kept || !empty($kept['voided_at'])) ? CarrierAccounts::usable($return->warehouse_uuid, Capability::RETURNS)->map(function (CarrierAccount $account) {
                $profile = Carriers::get($account->carrier)->profile();

                return self::named($account) + ['services' => $profile->services, 'default_service' => data_get($account->options, 'default_service'), 'needs_weight' => in_array(Requirement::PARCEL_WEIGHT, $profile->requires, true), 'needs_size' => in_array(Requirement::PARCEL_DIMENSIONS, $profile->requires, true)];
            })->values()->all() : [],
        ];
    }

    /**
     * A label from a connected carrier for goods that come back, from the customer to the return's warehouse.
     *
     * @param array{account?: string, service?: ?string, parcels?: array<int, array{weight?: mixed, length?: mixed, width?: mixed, height?: mixed}>} $data
     */
    public static function returnLabel(SalesReturn $return, array $data): SalesReturn
    {
        Fulfilment::allow('return sales-order');
        $kept = (array) data_get($return->meta, 'carrier_label');
        if ($kept && empty($kept['voided_at'])) {
            return $return;
        }
        if ($return->status !== 'expected') {
            throw new \RuntimeException("{$return->number} is " . ($return->status === 'cancelled' ? 'cancelled' : 'here already') . ', so it needs no label.');
        }
        $account = CarrierAccounts::usable($return->warehouse_uuid, Capability::RETURNS)->first(fn ($one) => in_array($data['account'] ?? null, [$one->public_id, $one->uuid], true)) ?? throw new \RuntimeException('Choose a connected carrier that makes return labels.');
        $driver  = CarrierAccounts::driver($account);
        $profile = $driver->profile();
        $order   = $return->salesOrder->loadMissing(['customer', 'items']);
        $return->loadMissing(['lines.product', 'lines.variant', 'warehouse.place']);
        $number                 = fn ($value) => is_numeric($value) && (float) $value > 0 ? (float) $value : null;
        $items                  = $return->lines->map(fn ($line) => new ParcelItem(Fulfilment::thing($line->product, $line->variant)['name'], (int) $line->expected, $line->variant?->sku ?: $line->product?->sku, $line->unit_price === null ? null : (int) round((float) $line->unit_price), Fulfilment::kilos($line->product, $line->variant), self::customs($line->product, 'hs_code'), self::customs($line->product, 'country_of_origin'), self::customs($line->product, 'customs_description')))->values()->all();
        $parcels                = collect((array) ($data['parcels'] ?? [[]]))->values()->map(fn ($parcel, $index) => new Parcel('RTN-' . ($index + 1), $number(data_get($parcel, 'weight')), $number(data_get($parcel, 'length')), $number(data_get($parcel, 'width')), $number(data_get($parcel, 'height')), $index ? 0 : (int) array_sum(array_map(fn (ParcelItem $item) => (int) $item->unitValue * $item->quantity, $items)), $index ? null : (implode(', ', array_unique(array_map(fn (ParcelItem $item) => $item->name, $items))) ?: null), $index ? [] : $items))->all();
        $service                = ($data['service'] ?? null) ?: data_get($account->options, 'default_service');
        [$from, $to]            = [self::destination($order), self::origin($return->warehouse)];
        [$incoterm, $exporting] = self::border($from, $to, ['incoterm' => $data['incoterm'] ?? null, 'export_reason' => $data['export_reason'] ?? 'return']);
        $request                = new ShipmentRequest(
            $return->uuid . ($kept ? '-' . ((int) data_get($kept, 'attempt') + 1) : ''), (string) $return->number, $from, $to, $parcels ?: [new Parcel('RTN-1')], $return->currency ?: PalletSettings::currency(), now(), null, $service,
            data_get($account->options, 'label_format') ?: ($profile->labelFormats[0] ?? null), data_get($account->options, 'label_size') ?: ($profile->sizeCodes()[0] ?? null), null, null, null, null, true, [], $incoterm, $exporting,
        );
        if ($missing = self::missing($profile, $request)) {
            throw new \RuntimeException(implode(' ', $missing));
        }
        try {
            $booking = $driver->returnLabel(CarrierAccounts::context($account, $profile), $request, $service);
        } catch (CarrierException $refused) {
            throw new \RuntimeException("{$profile->name}: {$refused->getMessage()}", 0, $refused);
        }
        $tracking = $booking->trackingNumber ?? ($booking->trackingNumbers()[0] ?? null);
        DB::transaction(function () use ($return, $booking, $tracking, $profile, $account, $driver, $kept, $service, $order) {
            $return->update(['method' => 'carrier', 'meta' => array_merge((array) $return->meta, ['carrier' => $profile->name, 'tracking_number' => $tracking, 'carrier_key' => $profile->key, 'carrier_label' => [
                'carrier_key'  => $profile->key, 'carrier' => $profile->name, 'account' => $account->name, 'account_uuid' => $account->uuid, 'reference' => $booking->reference, 'service' => $profile->serviceName($booking->service ?? $service), 'tracking_number' => $tracking,
                'tracking_url' => $booking->trackingUrl ?? ($tracking ? $driver->trackingUrl($tracking, CarrierAccounts::context($account, $profile)) : null), 'price' => $booking->amount, 'currency' => $booking->currency ? strtoupper($booking->currency) : null, 'made_at' => now()->toIso8601String(), 'attempt' => (int) data_get($kept, 'attempt') + ($kept ? 1 : 0), 'meta' => $booking->meta,
            ]])]);
            self::keep($booking->labels, null, $return);
            Selling::log($order, 'Return label made', 'status', array_filter(['return' => $return->number, 'carrier' => $profile->name, 'tracking' => $tracking, 'price' => $booking->amount, 'currency' => $booking->currency]));
        });

        return $return->refresh();
    }

    public static function voidReturnLabel(SalesReturn $return): SalesReturn
    {
        Fulfilment::allow('return sales-order');
        $kept = (array) data_get($return->meta, 'carrier_label');
        if (!$kept || !empty($kept['voided_at'])) {
            throw new \RuntimeException("{$return->number} has no label from a carrier.");
        }
        $account = CarrierAccount::where('company_uuid', $return->company_uuid)->where('uuid', $kept['account_uuid'] ?? null)->first();
        $driver  = Carriers::get($kept['carrier_key'] ?? null);
        if (!$account || !$driver?->profile()->can(Capability::CANCEL)) {
            throw new \RuntimeException("{$kept['carrier']} does not void labels from here. Cancel it with {$kept['carrier']}.");
        }
        try {
            $driver->cancel(CarrierAccounts::context($account), new Booking((string) $kept['reference'], $kept['tracking_number'] ?? null, null, [], null, null, null, null, TrackingStatus::PENDING, null, (array) ($kept['meta'] ?? [])));
        } catch (CarrierException $refused) {
            throw new \RuntimeException("{$kept['carrier']}: {$refused->getMessage()}", 0, $refused);
        }
        CarrierDocument::where('sales_return_uuid', $return->uuid)->delete();
        $return->update(['meta' => array_merge(array_diff_key((array) $return->meta, ['tracking_number' => 1]), ['carrier_label' => ['voided_at' => now()->toIso8601String()] + $kept])]);
        Selling::log($return->salesOrder, 'Return label voided', 'status', ['return' => $return->number, 'carrier' => $kept['carrier']]);

        return $return->refresh();
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    /** What a shipment shows of its carrier's booking; null for one whose carrier was typed. */
    public static function shown(Shipment $shipment): ?array
    {
        if (!$shipment->carrier_key) {
            return null;
        }
        $profile  = Carriers::get($shipment->carrier_key)?->profile();
        $data     = (array) $shipment->carrier_data;
        $isBooked = self::isBooked($shipment);
        $account  = CarrierAccount::withTrashed()->where('uuid', $shipment->carrier_account_uuid)->first();
        $isLive   = $isBooked && $profile && $account && !$account->trashed();

        return [
            'key'               => $shipment->carrier_key, 'name' => $shipment->carrier, 'kind' => $shipment->carrier_kind, 'logo' => $profile?->logo, 'account' => $account?->name, 'is_installed' => $profile !== null, 'reference' => $shipment->carrier_reference, 'state' => $shipment->carrier_state, 'status' => $shipment->carrier_status, 'status_at' => StockControl::at($shipment->carrier_status_at),
            'tracked_at'        => StockControl::at($shipment->tracked_at), 'tracking_numbers' => array_values((array) ($data['tracking_numbers'] ?? [])), 'driver' => $data['driver'] ?? null, 'proof' => $data['proof'] ?? null, 'pickup' => $data['pickup'] ?? null, 'documents' => self::documents($shipment), 'events' => CarrierTracking::events($shipment),
            'can_track'         => $isLive && $profile->can(Capability::TRACK) && !TrackingStatus::isFinal($shipment->carrier_status), 'can_void' => $isLive && $profile->can(Capability::CANCEL), 'can_pickup' => $isLive && $profile->can(Capability::PICKUP) && !$shipment->delivered_at && empty($data['pickup']), 'void_refusal' => $isBooked ? self::voidRefusal($shipment) : null,
            'can_cancel_pickup' => $isLive && !empty($data['pickup']) && $profile->can(Capability::PICKUP_CANCEL), 'pickup_left' => $data['pickup_left'] ?? null, 'is_unanswered' => self::isUnanswered($shipment), 'incoterm' => is_string($term = data_get($data, 'asked.incoterm')) ? strtoupper($term) : null, 'export_reason' => is_string($why = data_get($data, 'asked.export_reason')) ? strtolower($why) : null,
        ];
    }
}
