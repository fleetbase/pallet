<?php

namespace Fleetbase\Pallet\Carriers;

use Illuminate\Support\Carbon;

/**
 * Where a booking is now, and what happened to it. `track()` answers one; a webhook answers one for each booking
 * it is about, and there it has to say which: by `reference` (the booking's) or by `trackingNumber`.
 */
final class Tracking
{
    /**
     * @param string          $status         of {@see TrackingStatus}: where it is now
     * @param TrackingEvent[] $events         every event the carrier gave, in any order; Pallet keeps the new ones
     * @param ?Carbon         $arrivesAt      when the carrier now says it is there
     * @param ?array{name?: ?string, phone?: ?string, vehicle?: ?string, plate?: ?string, photo?: ?string} $driver
     * @param ?array{signed_by?: ?string, photo_url?: ?string, signature_url?: ?string, note?: ?string} $proof of delivery
     * @param ?int            $amount         what it costs now, in minor units, when the carrier changed the price
     * @param ?string         $newReference   the carrier replaced the booking by another one (a courier that re-assigns an order under a new id): from now on this is its reference
     */
    public function __construct(
        public readonly string $status,
        public readonly array $events = [],
        public readonly ?Carbon $arrivesAt = null,
        public readonly ?array $driver = null,
        public readonly ?array $proof = null,
        public readonly ?string $trackingUrl = null,
        public readonly ?string $reference = null,
        public readonly ?string $trackingNumber = null,
        public readonly ?int $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $newReference = null,
    ) {
        if (!TrackingStatus::isKnown($status)) {
            throw new \InvalidArgumentException("\"{$status}\" is not a tracking status.");
        }
    }
}
