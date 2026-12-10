<?php

declare(strict_types=1);

namespace AIArmada\Seating\Data;

final readonly class SeatOverviewData
{
    public function __construct(
        public int $seatMapCount,
        public int $totalSeatCount,
        public int $blockedSeatCount,
    ) {}
}
