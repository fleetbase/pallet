<?php

namespace Fleetbase\Pallet\Carriers;

use Illuminate\Support\Carbon;

/**
 * What is to be carried: from where, to whom, in which parcels. The same request goes to `rates()` and, with the
 * rate somebody chose, to `book()`.
 */
final class ShipmentRequest
{
    /**
     * @param string   $reference    the same for every attempt at the same booking: give it to the carrier as its idempotency key, so a booking tried twice is made once
     * @param string   $number       what people call it: the sales order's number, or the return's
     * @param Parcel[] $parcels
     * @param string   $currency     of the parcels' values and of `insured`
     * @param ?int     $insured      what it is insured for, in minor units, when somebody asked
     * @param ?string  $service      the service somebody asked for (a return label, an account's default); null: any
     * @param ?string  $labelFormat  `pdf`, `zpl` or `png`, as the account is set
     * @param ?Carbon  $readyFrom    a courier may come from then
     * @param ?Carbon  $readyUntil   and until then
     * @param ?string  $proof        `photo`, `signature` or null: what the customer has to give on delivery
     * @param bool     $isReturn     the goods come back: `from` is the customer
     * @param array<string, mixed> $options whatever the carrier's own part of a screen added (see docs/carriers.md, "Options of your own")
     */
    public function __construct(
        public readonly string $reference,
        public readonly string $number,
        public readonly Address $from,
        public readonly Address $to,
        public readonly array $parcels,
        public readonly string $currency,
        public readonly ?Carbon $shipOn = null,
        public readonly ?int $insured = null,
        public readonly ?string $service = null,
        public readonly ?string $labelFormat = null,
        public readonly ?string $labelSize = null,
        public readonly ?Carbon $readyFrom = null,
        public readonly ?Carbon $readyUntil = null,
        public readonly ?string $proof = null,
        public readonly ?string $note = null,
        public readonly bool $isReturn = false,
        public readonly array $options = [],
    ) {
    }

    public function isInternational(): bool
    {
        return $this->from->country && $this->to->country && strtoupper($this->from->country) !== strtoupper($this->to->country);
    }

    /** Kilograms, or null when a parcel has no weight. */
    public function weight(): ?float
    {
        $weights = array_map(fn (Parcel $parcel) => $parcel->weight, $this->parcels);

        return in_array(null, $weights, true) ? null : round(array_sum($weights), 3);
    }

    /** Minor units. */
    public function value(): int
    {
        return (int) array_sum(array_map(fn (Parcel $parcel) => (int) $parcel->value, $this->parcels));
    }
}
