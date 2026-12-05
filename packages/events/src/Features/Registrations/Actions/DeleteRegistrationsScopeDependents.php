<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Actions;

use AIArmada\Events\Features\Registrations\Models\EventRegistrationQuestion;
use AIArmada\Events\Features\Registrations\Queries\RegistrationDeletionTree;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use InvalidArgumentException;
use LogicException;

final readonly class DeleteRegistrationsScopeDependents
{
    public function __construct(private RegistrationDeletionTree $tree, private DeleteRegistrationDependents $deletion) {}

    public function deleteForScope(string $scopeType, string $scopeId, ?string $morphClass = null): void
    {
        $column = match ($scopeType) {
            'event' => 'event_id',
            'occurrence' => 'event_occurrence_id',
            'session' => 'event_session_id',
            default => throw new InvalidArgumentException(sprintf('Unknown event scope type [%s].', $scopeType)),
        };

        $class = ModelResolver::registrationClass();
        $connection = (new $class)->getConnection();

        $connection->transaction(function () use ($class, $connection, $scopeType, $scopeId, $column): void {
            $scopeClass = ModelResolver::resolve($scopeType);
            $scope = $scopeClass::query()->whereKey($scopeId)->firstOrFail();
            $eventId = $scopeType === 'event' ? $scopeId : (string) $scope->getAttribute('event_id');
            $event = EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

            if ($event->getConnection() !== $connection || $scope->getConnection() !== $connection || (new EventRegistrationQuestion)->getConnection() !== $connection) {
                throw new LogicException('Registration scope deletion requires a shared database connection.');
            }

            $roots = $scopeType === 'event' ? null : array_values($class::query()
                ->where($column, $scopeId)
                ->where('event_id', $eventId)
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all());

            $this->deletion->deleteOrdered($this->tree->forEvent($eventId, $roots));

            foreach (EventRegistrationQuestion::query()->where($column, $scopeId)->lazyById(200) as $question) {
                if ($question->delete() !== true) {
                    throw new LogicException('Registration question deletion was vetoed.');
                }
            }
        });
    }
}
