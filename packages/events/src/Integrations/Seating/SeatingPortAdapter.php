<?php

declare(strict_types=1);

namespace AIArmada\Events\Integrations\Seating;

use AIArmada\Events\Contracts\SeatingPort;
use AIArmada\Events\Platform\ModelResolver;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Exceptions\InsufficientSeatsException;
use AIArmada\Seating\Exceptions\SeatMapNotFoundException;
use AIArmada\Seating\Exceptions\SeatSectionNotFoundException;
use AIArmada\Seating\Features\Maps\Actions\DeleteSeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Maps\Queries\ResolveSeatMapForHostAction;
use AIArmada\Seating\Features\Reservations\Actions\ConvertHoldsToAllocationsAction;
use AIArmada\Seating\Features\Reservations\Actions\EnsureSeatHoldAction;
use AIArmada\Seating\Features\Reservations\Actions\EnsureSectionAllocationAction;
use AIArmada\Seating\Features\Reservations\Actions\ReleaseAllocationsAction;
use AIArmada\Seating\Features\Reservations\Models\SeatAllocation;
use AIArmada\Seating\Features\Reservations\Models\SeatHold;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketTypeSeatingOption;
use AIArmada\Ticketing\States\Activated;
use AIArmada\Ticketing\States\Issued;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final class SeatingPortAdapter implements SeatingPort
{
    private function ensureAvailable(): void
    {
        if (! class_exists(SeatMap::class)) {
            throw new RuntimeException('The AIArmada seating integration is unavailable.');
        }
    }

    public function hasActiveSeatMap(string $scopeType, string $scopeId): bool
    {
        $this->ensureAvailable();

        return $this->resolveActiveMap($scopeType, $scopeId) !== null;
    }

    public function holdSeats(
        string $scopeType,
        string $scopeId,
        string $seatingMode,
        int $quantity,
        ?string $heldByType = null,
        ?string $heldById = null,
    ): array {
        $this->ensureAvailable();

        $mode = SeatingMode::from($seatingMode);

        if (! $mode->requiresAllocation() || $mode === SeatingMode::GeneralAdmission) {
            return [];
        }

        $map = $this->resolveActiveMap($scopeType, $scopeId);

        if ($map === null) {
            return [];
        }

        return $map->getConnection()->transaction(function () use ($map, $quantity, $mode, $heldByType, $heldById): array {
            $map = app(ResolveSeatMapForHostAction::class)->lockUnchangedAttachment($map);
            $holds = app(EnsureSeatHoldAction::class)->handle(
                mapId: (string) $map->getKey(),
                quantity: $quantity,
                mode: $mode,
                heldByType: $heldByType,
                heldById: $heldById,
            );

            return array_values($holds
                ->map(static fn (SeatHold $hold): string => (string) $hold->getKey())
                ->all());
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
        $this->ensureAvailable();

        $mode = SeatingMode::from($seatingMode);

        if (! $mode->requiresAllocation()) {
            return [];
        }

        $map = $this->resolveActiveMap($scopeType, $scopeId);

        if ($map === null) {
            throw new SeatMapNotFoundException('No active seat map found for the event scope.');
        }

        return $map->getConnection()->transaction(function () use ($map, $mode, $ticketTypeId, $allocatedToType, $allocatedToId, $reference): array {
            $map = app(ResolveSeatMapForHostAction::class)->lockUnchangedAttachment($map);

            if ($mode === SeatingMode::GeneralAdmission) {
                $section = $this->sectionFor(TicketType::query()->findOrFail($ticketTypeId), $map);

                $allocation = app(EnsureSectionAllocationAction::class)->handle(
                    sectionId: (string) $section->getKey(),
                    allocToType: $allocatedToType,
                    allocToId: $allocatedToId,
                    reference: $reference,
                );

                return [(string) $allocation->getKey()];
            }

            $holds = app(EnsureSeatHoldAction::class)->handle(
                mapId: (string) $map->getKey(),
                quantity: 1,
                mode: $mode,
                heldByType: $allocatedToType,
                heldById: $allocatedToId,
                reference: $reference,
            );

            $allocations = app(ConvertHoldsToAllocationsAction::class)->handle(
                holds: $holds,
                allocToType: $allocatedToType,
                allocToId: $allocatedToId,
                reference: $reference,
            );

            if ($allocations->count() !== 1) {
                throw new InsufficientSeatsException('Unable to convert the seat hold into an allocation.');
            }

            return array_values($allocations
                ->map(static fn (SeatAllocation $allocation): string => (string) $allocation->getKey())
                ->all());
        });
    }

    public function releaseAllocations(string $allocatedToType, string $allocatedToId): int
    {
        $this->ensureAvailable();

        return app(ReleaseAllocationsAction::class)->handle($allocatedToType, $allocatedToId);
    }

    public function allocatePassSeats(string $passId): void
    {
        $this->ensureAvailable();

        (new Pass)->getConnection()->transaction(function () use ($passId): void {
            $pass = Pass::query()->whereKey($passId)->lockForUpdate()->first();

            if (! $pass instanceof Pass || ! ($pass->status instanceof Issued || $pass->status instanceof Activated) || ! $pass->isValid()) {
                return;
            }

            if ($pass->seatAllocations()->withoutOwnerScope()->where('status', 'active')->exists()) {
                return;
            }

            $pass->load('ticketType.ticketable');
            $ticketType = $pass->ticketType;

            if (! $ticketType instanceof TicketType) {
                return;
            }

            $seatingMode = $ticketType->seating_mode;

            if ($seatingMode === null || ! $seatingMode->requiresAllocation()) {
                return;
            }

            $scope = $this->passScope($pass);

            if ($scope === null) {
                return;
            }

            $map = $this->resolveActiveMap($scope['type'], $scope['id']);

            if ($map === null) {
                throw new SeatMapNotFoundException('No active seat map found for the event scope.');
            }

            if ($map->getConnection() !== $pass->getConnection()) {
                throw new InvalidArgumentException('The pass and seat map must share a database connection.');
            }

            $map = app(ResolveSeatMapForHostAction::class)->lockUnchangedAttachment($map);

            if ($seatingMode === SeatingMode::GeneralAdmission) {
                app(EnsureSectionAllocationAction::class)->handle(
                    sectionId: (string) $this->sectionFor($ticketType, $map)->getKey(),
                    allocToType: $pass->getMorphClass(),
                    allocToId: (string) $pass->getKey(),
                    reference: $pass->pass_no,
                );

                return;
            }

            $holds = app(EnsureSeatHoldAction::class)->handle(
                mapId: (string) $map->getKey(),
                quantity: 1,
                mode: $seatingMode,
                heldByType: $pass->getMorphClass(),
                heldById: (string) $pass->getKey(),
                reference: (string) $pass->getKey(),
            );

            $allocations = app(ConvertHoldsToAllocationsAction::class)->handle(
                holds: $holds,
                allocToType: $pass->getMorphClass(),
                allocToId: (string) $pass->getKey(),
                reference: $pass->pass_no,
            );

            if ($allocations->count() !== 1) {
                throw new InsufficientSeatsException('Unable to convert a seat hold for the pass.');
            }
        });
    }

    public function resolveScopeSeatMapId(string $scopeType, string $scopeId): ?string
    {
        $this->ensureAvailable();

        $map = $this->resolveActiveMap($scopeType, $scopeId);

        return $map instanceof SeatMap ? (string) $map->getKey() : null;
    }

    public function deleteScopeChildren(string $scopeType, string $scopeId, ?string $morphClass = null): void
    {
        $this->ensureAvailable();

        if ($scopeType === 'registration') {
            $registrationClass = ModelResolver::registrationClass();
            $type = $morphClass ?? (new $registrationClass)->getMorphClass();

            app(ReleaseAllocationsAction::class)->handle($type, $scopeId);

            return;
        }

        $modelClass = $this->scopeModelClass($scopeType);
        $type = $morphClass ?? (new $modelClass)->getMorphClass();

        SeatMap::query()
            ->where('seatable_type', $type)
            ->where('seatable_id', $scopeId)
            ->chunkById(200, function (iterable $maps): void {
                foreach ($maps as $map) {
                    app(DeleteSeatMap::class)->handle($map);
                }
            });
    }

    /**
     * @return array{type: string, id: string}|null
     */
    private function passScope(Pass $pass): ?array
    {
        $sessionClass = ModelResolver::sessionClass();
        $occurrenceClass = ModelResolver::occurrenceClass();
        $eventClass = ModelResolver::eventClass();
        $ticketable = $pass->ticketable;

        $sessionId = $pass->session_id ?? ($ticketable instanceof $sessionClass ? $ticketable->getKey() : null);

        if ($sessionId !== null) {
            return ['type' => 'session', 'id' => (string) $sessionId];
        }

        $occurrenceId = $pass->occurrence_id ?? ($ticketable instanceof $occurrenceClass ? $ticketable->getKey() : null);

        if ($occurrenceId !== null) {
            return ['type' => 'occurrence', 'id' => (string) $occurrenceId];
        }

        if ($ticketable instanceof $eventClass) {
            return ['type' => 'event', 'id' => (string) $ticketable->getKey()];
        }

        return null;
    }

    private function resolveActiveMap(string $scopeType, string $scopeId): ?SeatMap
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
            $map = app(ResolveSeatMapForHostAction::class)->handle($candidate, SeatingMode::Assigned);

            if ($map instanceof SeatMap) {
                return $map;
            }
        }

        return null;
    }

    private function sectionFor(TicketType $ticketType, SeatMap $map): SeatSection
    {
        $option = $ticketType->seatingOptions()
            ->with('section')
            ->whereHas('section', static fn ($query) => $query->where('seat_map_id', $map->getKey()))
            ->orderBy('id')
            ->first();

        if (! $option instanceof TicketTypeSeatingOption) {
            throw new SeatSectionNotFoundException('No seating option configured for this ticket type matches the active seat map.');
        }

        $section = $option->section;

        if (! $section instanceof SeatSection) {
            throw new SeatSectionNotFoundException('The configured seat section does not belong to the resolved seat map.');
        }

        return $section;
    }

    private function scopeModel(string $scopeType, string $scopeId): Model
    {
        $modelClass = $this->scopeModelClass($scopeType);

        $model = $modelClass::query()->findOrFail($scopeId);

        return $model;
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
