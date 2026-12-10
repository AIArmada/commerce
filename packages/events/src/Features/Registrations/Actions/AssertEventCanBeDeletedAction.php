<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Actions;

use AIArmada\Events\Features\Registrations\Api\RegistrationDeletionPreflight;
use AIArmada\Events\Features\Registrations\Queries\RegistrationDeletionTree;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use LogicException;

final readonly class AssertEventCanBeDeletedAction implements RegistrationDeletionPreflight
{
    public function __construct(private RegistrationDeletionTree $tree) {}

    public function assertEventCanBeDeleted(string $eventId): void
    {
        $class = ModelResolver::registrationClass();
        $connection = (new $class)->getConnection();

        $connection->transaction(function () use ($eventId, $connection): void {
            $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

            if ($event->getConnection() !== $connection) {
                throw new LogicException('Event and registrations must share a database connection.');
            }

            $this->tree->forEvent($eventId);
        });
    }
}
