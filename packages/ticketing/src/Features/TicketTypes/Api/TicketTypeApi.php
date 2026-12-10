<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Api;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\Ticketing\Data\TicketTypeData;

interface TicketTypeApi
{
    /** @return class-string */
    public function ticketTypeModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createTicketType(string $ticketableType, string $ticketableId, array $attributes): TicketTypeData;

    /** @param array<string, mixed> $attributes */
    public function updateTicketType(string $ticketTypeId, string $ticketableType, string $ticketableId, array $attributes): TicketTypeData;

    public function deleteTicketType(string $ticketTypeId, ?string $ticketableType = null, ?string $ticketableId = null): bool;

    public function lockIssuanceData(string $ticketTypeId): TicketTypeIssuanceData;

    public function issuanceDataFor(string $ticketableType, string $ticketableId): ?TicketTypeIssuanceData;

    public function isTicketType(string $ticketableType): bool;

    /** @param array<string, mixed> $attributes */
    public function ensureTicketType(string $ticketableType, string $ticketableId, array $attributes = []): string;

    public function deleteTicketTypesForTicketable(string $ticketableType, string $ticketableId): void;

    public function addRequiredBundles(mixed $cart, string $ticketTypeId): void;

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $extraAttributes
     */
    public function addTicketTypeToCart(mixed $cart, string $ticketTypeId, int $quantity = 1, array $participants = [], array $extraAttributes = []): void;

    public function attachTicketTypeSeatSection(RecordReference $ticketable, RecordReference $host, string $ticketTypeId, string $seatMapId, string $seatSectionId, ?int $allowedQuantity = null): void;

    /** @return list<TicketTypeComponentData> */
    public function expandTicketTypeComponents(string $ticketTypeId, int $multiplier = 1): array;

    public function seatingSectionIdForTicketTypeOnSeatMap(string $ticketTypeId, string $seatMapId): ?string;

    public function ticketTypeIsHidden(string $ticketTypeId): bool;

    public function ticketTypeHasInventory(string $ticketTypeId, int $quantity): bool;

    public function ticketTypeHasInventoryLevels(string $ticketTypeId): bool;
}
