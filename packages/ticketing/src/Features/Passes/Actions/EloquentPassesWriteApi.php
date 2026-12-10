<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\Ticketing\Features\Passes\Api\PassesWriteApi;

final readonly class EloquentPassesWriteApi implements PassesWriteApi
{
    public function __construct(
        private PassDetacher $detacher,
    ) {}

    public function detachPassesFromTicketType(string $ticketTypeId, ?string $ownerType, string | int | null $ownerId): void
    {
        $this->detacher->detachFromTicketType($ticketTypeId, $ownerType, $ownerId);
    }
}
