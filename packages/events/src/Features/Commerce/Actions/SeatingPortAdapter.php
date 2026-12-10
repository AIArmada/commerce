<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Commerce\Actions;

use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Events\Contracts\SeatingPort;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Exceptions\InsufficientSeatsException;
use AIArmada\Seating\Exceptions\SeatMapNotFoundException;
use AIArmada\Seating\Exceptions\SeatSectionNotFoundException;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Reservations\Api\ReservationsApi;
use AIArmada\Seating\Features\Reservations\Api\ReservationsWriteApi;
use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\Passes\Api\PassSeatingData;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class SeatingPortAdapter implements SeatingPort
{
    public function __construct(
        private readonly MapsApi $seatMaps,
        private readonly ReservationsApi $reservations,
        private readonly ReservationsWriteApi $reservationsWrite,
        private readonly PassesApi $passesApi,
        private readonly TicketTypeApi $ticketTypes,
    ) {}

    public function hasActiveSeatMap(string $scopeType, string $scopeId): bool
    {
        return $this->resolveActiveMapId($scopeType, $scopeId) !== null;
    }

    public function holdSeats(
        string $scopeType,
        string $scopeId,
        string $seatingMode,
        int $quantity,
        ?string $heldByType = null,
        ?string $heldById = null,
    ): array {
        $mode = SeatingMode::from($seatingMode);

        if (! $mode->requiresAllocation() || $mode === SeatingMode::GeneralAdmission) {
            return [];
        }

        $mapId = $this->resolveActiveMapId($scopeType, $scopeId);

        if ($mapId === null) {
            return [];
        }

        $seatMapClass = ModelClassGuard::assertModelClass($this->seatMaps->seatMapModelClass());

        return (new $seatMapClass)->getConnection()->transaction(function () use ($mapId, $quantity, $mode, $heldByType, $heldById): array {
            $mapId = $this->seatMaps->lockUnchangedSeatMapAttachment($mapId);

            return $this->reservations->ensureSeatHolds(
                mapId: $mapId,
                quantity: $quantity,
                mode: $mode,
                heldByType: $heldByType,
                heldById: $heldById,
            );
        });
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
        $mode = SeatingMode::from($seatingMode);

        if (! $mode->requiresAllocation()) {
            return [];
        }

        $mapId = $this->resolveActiveMapId($scopeType, $scopeId);

        if ($mapId === null) {
            throw new SeatMapNotFoundException('No active seat map found for the event scope.');
        }

        $seatMapClass = ModelClassGuard::assertModelClass($this->seatMaps->seatMapModelClass());

        return (new $seatMapClass)->getConnection()->transaction(function () use ($mapId, $mode, $ticketTypeId, $allocatedToType, $allocatedToId, $reference): array {
            $mapId = $this->seatMaps->lockUnchangedSeatMapAttachment($mapId);

            if ($mode === SeatingMode::GeneralAdmission) {
                $sectionId = $this->ticketTypes->seatingSectionIdForTicketTypeOnSeatMap($ticketTypeId, $mapId);

                if ($sectionId === null) {
                    throw new SeatSectionNotFoundException('No seating option configured for this ticket type matches the active seat map.');
                }

                return [$this->reservations->ensureSectionAllocation(
                    sectionId: $sectionId,
                    allocToType: $allocatedToType,
                    allocToId: $allocatedToId,
                    reference: $reference,
                )];
            }

            $holds = $this->reservations->ensureSeatHolds(
                mapId: $mapId,
                quantity: 1,
                mode: $mode,
                heldByType: $allocatedToType,
                heldById: $allocatedToId,
                reference: $reference,
            );

            $allocations = $this->reservations->convertHoldsToAllocations(
                holdIds: $holds,
                allocToType: $allocatedToType,
                allocToId: $allocatedToId,
                reference: $reference,
            );

            if (count($allocations) !== 1) {
                throw new InsufficientSeatsException('Unable to convert the seat hold into an allocation.');
            }

            return $allocations;
        });
    }

    public function releaseAllocations(string $allocatedToType, string $allocatedToId): int
    {
        return $this->reservationsWrite->releaseAllocations($allocatedToType, $allocatedToId);
    }

    public function allocatePassSeats(string $passId): void
    {
        $passClass = ModelClassGuard::assertModelClass($this->passesApi->passModelClass());
        $seatMapClass = ModelClassGuard::assertModelClass($this->seatMaps->seatMapModelClass());

        (new $passClass)->getConnection()->transaction(function () use ($passId, $seatMapClass): void {
            $pass = $this->passesApi->lockPassForSeating($passId);

            if ($pass === null) {
                return;
            }

            $seatingMode = $pass->seatingMode;

            if ($seatingMode === null || ! $seatingMode->requiresAllocation()) {
                return;
            }

            $scope = $this->passScope($pass);

            if ($scope === null) {
                return;
            }

            $mapId = $this->resolveActiveMapId($scope['type'], $scope['id']);

            if ($mapId === null) {
                throw new SeatMapNotFoundException('No active seat map found for the event scope.');
            }

            if ((new $seatMapClass)->getConnection()->getName() !== $pass->connectionName) {
                throw new InvalidArgumentException('The pass and seat map must share a database connection.');
            }

            $mapId = $this->seatMaps->lockUnchangedSeatMapAttachment($mapId);

            if ($seatingMode === SeatingMode::GeneralAdmission) {
                if ($pass->ticketTypeId === null) {
                    return;
                }

                $sectionId = $this->ticketTypes->seatingSectionIdForTicketTypeOnSeatMap($pass->ticketTypeId, $mapId);

                if ($sectionId === null) {
                    throw new SeatSectionNotFoundException('No seating option configured for this ticket type matches the active seat map.');
                }

                $this->reservations->ensureSectionAllocation(
                    sectionId: $sectionId,
                    allocToType: $pass->morphType,
                    allocToId: $pass->id,
                    reference: $pass->passNo,
                );

                return;
            }

            $holds = $this->reservations->ensureSeatHolds(
                mapId: $mapId,
                quantity: 1,
                mode: $seatingMode,
                heldByType: $pass->morphType,
                heldById: $pass->id,
                reference: $pass->id,
            );

            $allocations = $this->reservations->convertHoldsToAllocations(
                holdIds: $holds,
                allocToType: $pass->morphType,
                allocToId: $pass->id,
                reference: $pass->passNo,
            );

            if (count($allocations) !== 1) {
                throw new InsufficientSeatsException('Unable to convert a seat hold for the pass.');
            }
        });
    }

    public function resolveScopeSeatMapId(string $scopeType, string $scopeId): ?string
    {
        return $this->resolveActiveMapId($scopeType, $scopeId);
    }

    public function deleteScopeChildren(string $scopeType, string $scopeId, ?string $morphClass = null): void
    {
        if ($scopeType === 'registration') {
            $registrationClass = ModelResolver::registrationClass();
            $type = $morphClass ?? (new $registrationClass)->getMorphClass();

            $this->reservationsWrite->releaseAllocations($type, $scopeId);

            return;
        }

        $modelClass = $this->scopeModelClass($scopeType);
        $type = $morphClass ?? (new $modelClass)->getMorphClass();

        $this->seatMaps->deleteSeatMapsForHost($type, $scopeId);
    }

    /**
     * @return array{type: string, id: string}|null
     */
    private function passScope(PassSeatingData $pass): ?array
    {
        $sessionClass = ModelResolver::sessionClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $eventClass = ModelResolver::eventClass();

        $sessionId = $pass->sessionId
            ?? (($pass->ticketableType !== null && $pass->ticketableType === (new $sessionClass)->getMorphClass()) ? $pass->ticketableId : null);

        if ($sessionId !== null) {
            return ['type' => 'session', 'id' => (string) $sessionId];
        }

        $occurrenceId = $pass->occurrenceId
            ?? (($pass->ticketableType !== null && $pass->ticketableType === (new $occurrenceClass)->getMorphClass()) ? $pass->ticketableId : null);

        if ($occurrenceId !== null) {
            return ['type' => 'occurrence', 'id' => (string) $occurrenceId];
        }

        if ($pass->ticketableType !== null && $pass->ticketableType === (new $eventClass)->getMorphClass() && $pass->ticketableId !== null) {
            return ['type' => 'event', 'id' => (string) $pass->ticketableId];
        }

        return null;
    }

    private function resolveActiveMapId(string $scopeType, string $scopeId): ?string
    {
        $host = $this->scopeModel($scopeType, $scopeId);
        $candidates = [$host];

        if ($scopeType === 'session') {
            $occurrence = $this->related($host, 'occurrence');

            if ($occurrence instanceof Model) {
                $candidates[] = $occurrence;
            }
        }

        if (in_array($scopeType, ['session', 'occurrence'], true)) {
            $event = $this->related($host, 'event');

            if ($event instanceof Model) {
                $candidates[] = $event;
            }
        }

        foreach ($candidates as $candidate) {
            $mapId = $this->seatMaps->resolveSeatMapIdForHost(
                $candidate->getMorphClass(),
                (string) $candidate->getKey(),
            );

            if ($mapId !== null) {
                return $mapId;
            }
        }

        return null;
    }

    private function scopeModel(string $scopeType, string $scopeId): Model
    {
        $modelClass = $this->scopeModelClass($scopeType);

        return $modelClass::query()->findOrFail($scopeId);
    }

    /**
     * @return class-string<Model>
     */
    private function scopeModelClass(string $scopeType): string
    {
        return match ($scopeType) {
            'event' => ModelResolver::eventClass(),
            'occurrence' => ModelResolver::occurrenceClass(),
            'session' => ModelResolver::sessionClass(),
            default => throw new InvalidArgumentException(sprintf('Unsupported event scope type [%s].', $scopeType)),
        };
    }

    private function related(Model $model, string $relation): ?Model
    {
        if (! method_exists($model, $relation)) {
            return null;
        }

        $related = $model->getRelationValue($relation);

        return $related instanceof Model ? $related : null;
    }
}
