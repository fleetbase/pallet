<?php

namespace Fleetbase\Pallet\Support;

/** The order was changed by somebody else since the copy being saved was read. Answered with 409. */
class StaleOrder extends \RuntimeException
{
}
