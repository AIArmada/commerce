<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

final readonly class EventScopeWriteLock
{
    /** @return array{event_id: string, occurrence_id: ?string, session_id: ?string} */
    public function handle(Model $scope): array
    {
        $classes = [ModelResolver::eventClass(), ModelResolver::occurrenceClass(), ModelResolver::sessionClass()];

        if (! $scope->exists || ! array_any($classes, static fn (string $class): bool => $scope instanceof $class)) {
            throw new InvalidArgumentException('A persisted configured event scope is required.');
        }

        $connection = $scope->getConnection();

        foreach ($classes as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Event scope writes require a shared database connection.');
            }
        }

        if ($connection->transactionLevel() < 1) {
            throw new RuntimeException('Event scope writes require an active transaction.');
        }

        $resolved = EventScopeResolver::resolve($scope);
        EventWriteGuard::findOrFail($resolved['event_id'], lockForUpdate: true);

        if ($resolved['occurrence_id'] !== null) {
            $class = ModelResolver::occurrenceClass();
            $class::query()->where('event_id', $resolved['event_id'])->whereKey($resolved['occurrence_id'])->lockForUpdate()->firstOrFail();
        }

        $locked = $scope->newQuery()->whereKey($scope->getKey())->lockForUpdate()->firstOrFail();

        if ($resolved !== EventScopeResolver::resolve($locked)) {
            throw new RuntimeException('The event scope changed during synchronization.');
        }

        return $resolved;
    }
}
