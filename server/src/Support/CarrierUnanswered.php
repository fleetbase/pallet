<?php

namespace Fleetbase\Pallet\Support;

/**
 * A carrier was asked to take a shipment and did not answer: it may have taken it. The shipment is kept, waiting,
 * and is booked again under the same reference (see CarrierShipping::book()).
 */
class CarrierUnanswered extends \RuntimeException
{
}
