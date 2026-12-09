<?php

declare(strict_types=1);

namespace AIArmada\Events\Contracts;

use AIArmada\Cart\Cart;

interface TicketTypePort
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function ensureTicketType(string $targetType, string $targetId, array $attributes = []): string;

    public function deleteTicketTypesForTicketable(string $ticketableType, string $ticketableId): void;

    public function addRequiredBundles(Cart $cart, string $ticketTypeId): void;

    public function ticketTypeIdIfTicketType(string $type, string | int $id): ?string;
}
