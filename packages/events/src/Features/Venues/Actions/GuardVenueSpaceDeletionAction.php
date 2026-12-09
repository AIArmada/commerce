<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use AIArmada\Events\Platform\EventWriteGuard;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class GuardVenueSpaceDeletionAction
{
    public function handle(VenueSpace $space): void
    {
        $connection = $space->getConnection();

        if ($connection !== (new EventLocation)->getConnection() || $connection->transactionLevel() === 0) {
            throw new LogicException('Venue space deletion requires a shared database transaction.');
        }

        $space->newQuery()->whereKey($space->getKey())->lockForUpdate()->firstOrFail();

        if ($space->eventLocations()->withoutGlobalScope(EventWriteGuard::OWNER_SCOPE)->exists()) {
            throw ValidationException::withMessages([
                'space' => 'Spaces referenced by event locations cannot be deleted.',
            ]);
        }
    }
}
