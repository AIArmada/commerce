<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Queries;

use AIArmada\Cart\Cart;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Ticketing\Contracts\TicketableInterface;
use AIArmada\Ticketing\Data\TicketTypeData;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AddTicketTypeToCartAction;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AttachTicketTypeSeatSection;
use AIArmada\Ticketing\Features\TicketTypes\Actions\AutoAddRequiredTicketBundlesAction;
use AIArmada\Ticketing\Features\TicketTypes\Actions\DeleteTicketType;
use AIArmada\Ticketing\Features\TicketTypes\Actions\EnsureTicketTypeAction;
use AIArmada\Ticketing\Features\TicketTypes\Actions\ExpandTicketTypeComponentsAction;
use AIArmada\Ticketing\Features\TicketTypes\Actions\SaveTicketType;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeApi;
use AIArmada\Ticketing\Features\TicketTypes\Api\TicketTypeComponentData;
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
        private EnsureTicketTypeAction $ensure,
        private AutoAddRequiredTicketBundlesAction $requiredBundles,
        private AddTicketTypeToCartAction $addToCart,
        private AttachTicketTypeSeatSection $attachSeatSection,
        private ExpandTicketTypeComponentsAction $expandComponents,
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

    public function ensureTicketType(string $ticketableType, string $ticketableId, array $attributes = []): string
    {
        $ticketType = $this->ensure->handle($this->ticketable($ticketableType, $ticketableId), $attributes);

        return (string) $ticketType->getKey();
    }

    public function deleteTicketTypesForTicketable(string $ticketableType, string $ticketableId): void
    {
        TicketType::query()
            ->where('ticketable_type', $ticketableType)
            ->where('ticketable_id', $ticketableId)
            ->chunkById(200, function (iterable $ticketTypes): void {
                foreach ($ticketTypes as $ticketType) {
                    $this->delete->handle($ticketType);
                }
            });
    }

    public function addRequiredBundles(mixed $cart, string $ticketTypeId): void
    {
        if (! $cart instanceof Cart) {
            throw new InvalidArgumentException('A cart is required to add required ticket bundles.');
        }

        $ticketType = TicketType::query()->find($ticketTypeId);

        if (! $ticketType instanceof TicketType) {
            return;
        }

        $this->requiredBundles->handle($cart, $ticketType);
    }

    public function addTicketTypeToCart(mixed $cart, string $ticketTypeId, int $quantity = 1, array $participants = [], array $extraAttributes = []): void
    {
        if (! $cart instanceof Cart) {
            throw new InvalidArgumentException('A cart is required to add a ticket type.');
        }

        $ticketType = TicketType::query()->findOrFail($ticketTypeId);

        $this->addToCart->handle(
            cart: $cart,
            ticketType: $ticketType,
            quantity: $quantity,
            participants: $participants,
            extraAttributes: $extraAttributes,
        );
    }

    public function attachTicketTypeSeatSection(RecordReference $ticketable, RecordReference $host, string $ticketTypeId, string $seatMapId, string $seatSectionId, ?int $allowedQuantity = null): void
    {
        $this->attachSeatSection->handle(
            $this->ticketable($ticketable->type, $ticketable->id),
            $this->ticketable($host->type, $host->id),
            $ticketTypeId,
            $seatMapId,
            $seatSectionId,
            $allowedQuantity,
        );
    }

    public function expandTicketTypeComponents(string $ticketTypeId, int $multiplier = 1): array
    {
        $ticketType = TicketType::query()->find($ticketTypeId);

        if (! $ticketType instanceof TicketType) {
            return [];
        }

        $quantities = [];

        foreach ($this->expandComponents->handle($ticketType, $multiplier) as $componentTicketType) {
            $id = (string) $componentTicketType->getKey();
            $quantities[$id] = ($quantities[$id] ?? 0) + 1;
        }

        $components = [];

        foreach ($quantities as $componentTicketTypeId => $quantity) {
            $components[] = new TicketTypeComponentData(
                componentTicketTypeId: $componentTicketTypeId,
                quantity: $quantity,
            );
        }

        return $components;
    }

    public function seatingSectionIdForTicketTypeOnSeatMap(string $ticketTypeId, string $seatMapId): ?string
    {
        $ticketType = TicketType::query()->findOrFail($ticketTypeId);

        $option = $ticketType->seatingOptions()
            ->with('section')
            ->whereHas('section', static fn ($query) => $query->where('seat_map_id', $seatMapId))
            ->orderBy('id')
            ->first();

        if ($option === null) {
            return null;
        }

        $section = $option->section;

        return $section instanceof Model ? (string) $section->getKey() : null;
    }

    public function ticketTypeIsHidden(string $ticketTypeId): bool
    {
        $ticketType = TicketType::query()->find($ticketTypeId);

        return $ticketType instanceof TicketType && $ticketType->isHidden();
    }

    public function ticketTypeHasInventory(string $ticketTypeId, int $quantity): bool
    {
        $ticketType = TicketType::query()->find($ticketTypeId);

        return $ticketType instanceof TicketType && $ticketType->hasInventory($quantity);
    }

    public function ticketTypeHasInventoryLevels(string $ticketTypeId): bool
    {
        $ticketType = TicketType::query()->find($ticketTypeId);

        return $ticketType instanceof TicketType && $ticketType->inventoryLevels()->exists();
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
