<?php

declare(strict_types=1);

namespace AIArmada\Events\Platform;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final readonly class EventScopeWriteLock
{
    /** @return array{event_id: string, occurrence_id: ?string, session_id: ?string} */
    public function handle(Model $scope): array
    {
        $connection = $scope->getConnection();

        foreach ([ModelResolver::eventClass(), ModelResolver::occurrenceClass(), ModelResolver::sessionClass()] as $class) {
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
