<?php

declare(strict_types=1);

namespace AIArmada\Seating\Data;

final readonly class SeatSectionSnapshot
{
    public function __construct(
        public string $id,
        public string $seatMapId,
        public string $name,
        public string $code,
        public int $sortOrder,
        public int $capacity,
        public ?string $ownerType,
        public string | int | null $ownerId,
    ) {}
}
