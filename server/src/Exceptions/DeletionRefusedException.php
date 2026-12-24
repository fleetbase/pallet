<?php

namespace Fleetbase\Pallet\Exceptions;

/**
 * A record that will not be deleted, and the reason to tell whoever asked.
 *
 * Its own type because database errors are RuntimeExceptions too: catching the parent
 * would hand a caller an SQL error as though it were a reason.
 */
class DeletionRefusedException extends \RuntimeException
{
}
