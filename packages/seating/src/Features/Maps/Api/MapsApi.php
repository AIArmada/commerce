<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Api;

use AIArmada\Seating\Data\SeatMapRef;
use AIArmada\Seating\Data\SeatMapSnapshot;
use AIArmada\Seating\Data\SeatSectionSnapshot;
use AIArmada\Seating\Data\SeatSelectionData;
use AIArmada\Seating\Data\SeatSnapshot;

interface MapsApi
{
    public function resolveActiveMapId(?string $seatMapId, ?string $seatableType, ?string $seatableId): ?string;

    public function resolveMap(?string $seatMapId, ?string $seatableType, ?string $seatableId, bool $activeOnly = true): ?SeatMapRef;

    public function seatForSelection(string $seatId, string $mapId, ?string $sectionId = null): ?SeatSelectionData;

    /** @return array<string, string> Seat id to persisted seat status. */
    public function seatStatuses(string $mapId, ?string $sectionId = null): array;

    /** @return array<string, mixed> */
    public function layout(string $mapId, ?string $sectionId = null): array;

    public function lockActiveMap(string $mapId): ?SeatMapSnapshot;

    /**
     * @param  array<int, string>  $categoryPreferences
     * @param  array<int, string>  $excludedSeatIds
     * @return list<SeatSnapshot>
     */
    public function lockSeatCandidates(
        string $mapId,
        int $limit,
        array $categoryPreferences = [],
        array $excludedSeatIds = [],
    ): array;

    /**
     * @param  array<int, string>  $seatIds
     * @return list<SeatSnapshot>
     */
    public function seats(array $seatIds): array;

    /**
     * @param  array<int, string>  $seatIds
     * @return list<SeatSnapshot>
     */
    public function lockSeats(array $seatIds): array;

    /**
     * @param  array<int, string>  $sectionIds
     * @return list<SeatSectionSnapshot>
     */
    public function lockSections(array $sectionIds): array;

    public function lockSection(string $sectionId): ?SeatSectionSnapshot;
}
