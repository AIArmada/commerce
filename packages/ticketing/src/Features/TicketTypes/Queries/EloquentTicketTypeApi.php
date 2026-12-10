<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Queries;

use AIArmada\Ticketing\Contracts\TicketableInterface;
use AIArmada\Ticketing\Data\TicketTypeData;
use AIArmada\Ticketing\Features\TicketTypes\Actions\DeleteTicketType;
use AIArmada\Ticketing\Features\TicketTypes\Actions\SaveTicketType;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeIssuanceData;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;

final readonly class EloquentTicketTypeApi implements TicketTypeApi
{
    public function __construct(
        private SaveTicketType $save,
        private DeleteTicketType $delete,
        private MapTicketTypeData $mapper,
    ) {}

    /** @return class-string<Model> */
    public function ticketTypeModelClass(): string
    {
        return TicketType::class;
    }

    public function createTicketType(string $ticketableType, string $ticketableId, array $attributes): TicketTypeData
    {
        return $this->mapper->handle($this->save->handle($this->ticketable($ticketableType, $ticketableId), $attributes));
    }

    public function updateTicketType(string $ticketTypeId, string $ticketableType, string $ticketableId, array $attributes): TicketTypeData
    {
        return $this->mapper->handle($this->save->handle(
            $this->ticketable($ticketableType, $ticketableId),
            $attributes,
            TicketType::query()->findOrFail($ticketTypeId),
        ));
    }

    public function deleteTicketType(string $ticketTypeId, ?string $ticketableType = null, ?string $ticketableId = null): bool
    {
        $host = $ticketableType !== null && $ticketableId !== null
            ? $this->ticketable($ticketableType, $ticketableId)
            : null;

        return $this->delete->handle(TicketType::query()->findOrFail($ticketTypeId), $host);
    }

    public function lockIssuanceData(string $ticketTypeId): TicketTypeIssuanceData
    {
        return $this->describe(TicketType::query()->with('ticketable')->sharedLock()->findOrFail($ticketTypeId));
    }

    public function issuanceDataFor(string $ticketableType, string $ticketableId): ?TicketTypeIssuanceData
    {
        if (! $this->isTicketType($ticketableType)) {
            return null;
        }

        $ticketType = TicketType::query()->with('ticketable')->find($ticketableId);

        return $ticketType instanceof TicketType ? $this->describe($ticketType) : null;
    }

    public function isTicketType(string $ticketableType): bool
    {
        $class = Relation::getMorphedModel($ticketableType) ?? $ticketableType;

        return is_string($class) && is_a($class, TicketType::class, true);
    }

    private function describe(TicketType $ticketType): TicketTypeIssuanceData
    {
        $ticketable = $ticketType->ticketable;

        return new TicketTypeIssuanceData(
            id: (string) $ticketType->getKey(),
            ticketableType: (string) $ticketType->ticketable_type,
            ticketableId: (string) $ticketType->ticketable_id,
            transferWindowEndsAt: $ticketable instanceof TicketableInterface
                ? $ticketable->transferWindowEndsAt()
                : null,
        );
    }

    private function ticketable(string $ticketableType, string $ticketableId): Model
    {
        $class = Relation::getMorphedModel($ticketableType) ?? $ticketableType;

        if (! is_string($class) || ! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException('The ticketable type does not resolve to an Eloquent model.');
        }

        return $class::query()->findOrFail($ticketableId);
    }
}
