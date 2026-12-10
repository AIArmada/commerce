<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\TicketTypes\Api;

final readonly class TicketTypeComponentData
{
    public function __construct(
        public string $componentTicketTypeId,
        public int $quantity,
    ) {}
}
