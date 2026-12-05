<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Support\EventDeletionScope;
use AIArmada\Events\Platform\EventWriteGuard;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class GuardEventOccurrenceDeletionAction
{
    public function __construct(private EventDeletionScope $scope) {}

    public function handle(EventOccurrence $occurrence): void
    {
        $eventId = (string) $occurrence->event_id;
        $connection = $occurrence->getConnection();

        if ($connection->transactionLevel() === 0) {
            throw new LogicException('Occurrence deletion requires an active transaction.');
        }

        if ($this->scope->isDeleting($eventId)) {
            return;
        }

        $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

        if (! $event instanceof Event || $event->getConnection() !== $connection) {
            throw new LogicException('Event and occurrence must share a database connection.');
        }

        $current = $occurrence->newQuery()->whereKey($occurrence->getKey())->lockForUpdate()->firstOrFail();

        if ($current->event_id !== $eventId) {
            throw ValidationException::withMessages([
                'occurrences' => 'The occurrence event changed before deletion.',
            ]);
        }

        if ($event->published_at !== null && ! $event->occurrences()->whereKeyNot($occurrence->getKey())->exists()) {
            throw ValidationException::withMessages([
                'occurrences' => 'A published event must have at least one occurrence.',
            ]);
        }
    }
}
