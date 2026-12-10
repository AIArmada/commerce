<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Api;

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
}
