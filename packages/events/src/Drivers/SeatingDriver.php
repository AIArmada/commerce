<?php

declare(strict_types=1);

namespace AIArmada\Events\Drivers;

use AIArmada\Events\Contracts\EventSeatingDriver;
use AIArmada\Events\Contracts\SeatingPort;
use RuntimeException;

final class SeatingDriver implements EventSeatingDriver
{
    public function __construct(
        private readonly ?SeatingPort $seating = null,
    ) {}

    public function hasActiveSeatMap(string $scopeType, string $scopeId): bool
    {
        return $this->port()->hasActiveSeatMap($scopeType, $scopeId);
    }

    public function holdSeats(
        string $scopeType,
        string $scopeId,
        string $seatingMode,
        int $quantity,
        ?string $heldByType = null,
        ?string $heldById = null,
    ): array {
        return $this->port()->holdSeats($scopeType, $scopeId, $seatingMode, $quantity, $heldByType, $heldById);
    }

    public function allocateSeats(
        string $scopeType,
        string $scopeId,
        string $seatingMode,
        string $ticketTypeId,
        string $allocatedToType,
        string $allocatedToId,
        ?string $reference = null,
    ): array {
        return $this->port()->allocateSeats($scopeType, $scopeId, $seatingMode, $ticketTypeId, $allocatedToType, $allocatedToId, $reference);
    }

    public function allocatePassSeats(string $passId): void
    {
        $this->port()->allocatePassSeats($passId);
    }

    public function resolveScopeSeatMapId(string $scopeType, string $scopeId): ?string
    {
        return $this->port()->resolveScopeSeatMapId($scopeType, $scopeId);
    }

    public function releaseAllocations(string $allocatedToType, string $allocatedToId): int
    {
        return $this->port()->releaseAllocations($allocatedToType, $allocatedToId);
    }

    public function deleteScopeChildren(string $scopeType, string $scopeId, ?string $morphClass = null): void
    {
        $this->port()->deleteScopeChildren($scopeType, $scopeId, $morphClass);
    }

    private function port(): SeatingPort
    {
        return $this->seating ?? throw new RuntimeException('The AIArmada seating integration is unavailable.');
    }
}
