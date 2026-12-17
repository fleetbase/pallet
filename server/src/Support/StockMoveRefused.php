<?php

namespace Fleetbase\Pallet\Support;

/** A move that cannot go through as asked, with every reason and which of them can be allowed. */
class StockMoveRefused extends \RuntimeException
{
    /** @param array<int, array{kind: string, level: string, message: string}> $issues */
    public function __construct(public array $issues)
    {
        $first = collect($issues)->firstWhere('level', 'stop') ?? $issues[0];
        parent::__construct($first['message']);
    }
}
