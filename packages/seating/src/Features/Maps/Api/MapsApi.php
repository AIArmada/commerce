<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Api;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Seating\Data\SeatMapRef;
use AIArmada\Seating\Data\SeatMapSnapshot;
use AIArmada\Seating\Data\SeatOverviewData;
use AIArmada\Seating\Data\SeatSectionSnapshot;
use AIArmada\Seating\Data\SeatSelectionData;
use AIArmada\Seating\Data\SeatSnapshot;

interface MapsApi
{
    /** @return class-string */
    public function seatMapModelClass(): string;

    /** @return class-string */
    public function seatSectionModelClass(): string;

    /** @return class-string */
    public function seatModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createSeatMap(array $attributes, ?RecordReference $host = null): SeatMapRef;

    /** @param array<string, mixed> $attributes */
    public function updateSeatMap(string $seatMapId, array $attributes, ?RecordReference $host = null): SeatMapRef;

    public function deleteSeatMap(string $seatMapId, ?RecordReference $host = null): bool;

    public function seatOverviewCounts(): SeatOverviewData;

    public function resolveActiveMapId(?string $seatMapId, ?string $seatableType, ?string $seatableId): ?string;

    public function resolveMap(?string $seatMapId, ?string $seatableType, ?string $seatableId, bool $activeOnly = true): ?SeatMapRef;

    public function seatForSelection(string $seatId, string $mapId, ?string $sectionId = null): ?SeatSelectionData;

    /** @return array<string, string> Seat id to persisted seat status. */
    public function seatStatuses(string $mapId, ?string $sectionId = null): array;

    /** @return array<string, mixed> */
    public function layout(string $mapId, ?string $sectionId = null): array;

    public function lockActiveMap(string $mapId): ?SeatMapSnapshot;

    public function lockMapForHost(string $mapId, RecordReference $host): void;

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

    /** @param array<string, mixed> $seating */
    public function createAdmissionSeatMap(RecordReference $host, array $seating): SeatMapRef;

    /** @return list<SeatSectionSnapshot> */
    public function seatSectionsForSeatMap(string $seatMapId): array;

    public function attachSeatMapToHost(RecordReference $host, string $seatMapId): void;

    public function detachSeatMapFromHost(RecordReference $host, string $seatMapId): void;

    /**
     * @param  list<string>  $seatMapIds
     * @return list<SeatMapSyncData>
     */
    public function lockSeatMapsForHostSync(array $seatMapIds, string $seatableType, string $seatableId): array;

    public function resolveSeatMapIdForHost(string $hostType, string $hostId): ?string;

    public function lockUnchangedSeatMapAttachment(string $seatMapId): string;

    public function deleteSeatMapsForHost(string $seatableType, string $seatableId): void;
}
