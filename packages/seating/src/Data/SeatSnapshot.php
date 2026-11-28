<?php

declare(strict_types=1);

namespace AIArmada\Seating\Data;

final readonly class SeatSnapshot
{
    public function __construct(
        public string $id,
        public string $sectionId,
        public string $sectionCode,
        public string $sectionName,
        public int $sectionCapacity,
        public string $status,
        public ?string $category,
        public string $rowLabel,
        public string $seatLabel,
        public int $rowNumber,
        public int $columnNumber,
        public ?string $ownerType,
        public string | int | null $ownerId,
    ) {}
}
