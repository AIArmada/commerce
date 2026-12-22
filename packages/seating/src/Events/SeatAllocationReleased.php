<?php

declare(strict_types=1);

namespace AIArmada\Seating\Events;

use AIArmada\Seating\Data\SeatAllocationData;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final class SeatAllocationReleased implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly SeatAllocationData $allocation,
    ) {}
}
