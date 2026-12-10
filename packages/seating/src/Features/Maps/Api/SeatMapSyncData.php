<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Api;

final readonly class SeatMapSyncData
{
    public function __construct(
        public string $id,
        public ?string $seatableType,
        public ?string $seatableId,
    ) {}
}
