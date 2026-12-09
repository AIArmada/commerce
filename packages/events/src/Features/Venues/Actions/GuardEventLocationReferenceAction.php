<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Venues\Actions;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class GuardEventLocationReferenceAction
{
    public function handle(EventLocation $location): void
    {
        if ($location->venue_space_id === null || ($location->exists && ! $location->isDirty('venue_space_id'))) {
            return;
        }

        $connection = $location->getConnection();
        $space = $location->venueSpace();

        if ($space->getRelated()->getConnection() !== $connection || $connection->transactionLevel() === 0) {
            throw new LogicException('Event location and venue space must share an active database transaction.');
        }

        if ($space->lockForUpdate()->first(['id']) === null) {
            throw ValidationException::withMessages(['venue_space_id' => 'The selected space is unavailable.']);
        }
    }
}
