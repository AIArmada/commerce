<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Queries;

use AIArmada\Ticketing\Features\Passes\Api\PassesApi;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Persistence\PassDetacher;
use AIArmada\Ticketing\Features\Passes\Policies\PassTransferPolicy;
use Illuminate\Foundation\Auth\User;

final readonly class EloquentPassesApi implements PassesApi
{
    public function __construct(
        private PassDetacher $detacher,
        private PassTransferPolicy $transferPolicy,
    ) {}

    public function detachPassesFromTicketType(string $ticketTypeId, ?string $ownerType, string | int | null $ownerId): void
    {
        $this->detacher->detachFromTicketType($ticketTypeId, $ownerType, $ownerId);
    }

    public function canTransfer(User $user, Pass $pass): bool
    {
        return $this->transferPolicy->transfer($user, $pass);
    }
}
