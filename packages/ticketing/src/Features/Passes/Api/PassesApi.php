<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Api;

use AIArmada\Ticketing\Features\Passes\Models\Pass;
use Illuminate\Foundation\Auth\User;

interface PassesApi
{
    public function detachPassesFromTicketType(string $ticketTypeId, ?string $ownerType, string | int | null $ownerId): void;

    public function canTransfer(User $user, Pass $pass): bool;
}
