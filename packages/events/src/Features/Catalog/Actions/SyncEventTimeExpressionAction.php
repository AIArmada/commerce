<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Data\EventTimeExpressionWrite;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Platform\EventScopeResolver;
use AIArmada\Events\Platform\EventWriteGuard;
use AIArmada\Events\Platform\ModelResolver;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

final readonly class SyncEventTimeExpressionAction
{
    public function handle(
        Event | EventOccurrence | EventSession $scope,
        string $anchorType,
        ?EventTimeExpressionWrite $data,
    ): ?string {
        if (mb_trim($anchorType) === '' || ($data !== null && (mb_trim($data->timeMode) === '' || ($data->offsetMinutes !== null && $data->offsetMinutes < 0)))) {
            throw new InvalidArgumentException('Invalid event time expression.');
        }

        $connection = $scope->getConnection();

        foreach ([ModelResolver::eventClass(), ModelResolver::occurrenceClass(), ModelResolver::sessionClass(), EventTimeExpression::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Event time expressions and their scope must share a database connection.');
            }
        }

        return $connection->transaction(function () use ($scope, $anchorType, $data): ?string {
            $resolved = EventScopeResolver::resolve($scope);
            EventWriteGuard::findOrFail($resolved['event_id'], lockForUpdate: true);

            if ($resolved['occurrence_id'] !== null) {
                $occurrenceClass = ModelResolver::occurrenceClass();
                $occurrenceClass::query()->where('event_id', $resolved['event_id'])->whereKey($resolved['occurrence_id'])->lockForUpdate()->firstOrFail();
            }

            $locked = $scope->newQuery()->whereKey($scope->getKey())->lockForUpdate()->firstOrFail();

            if ($resolved !== EventScopeResolver::resolve($locked)) {
                throw new RuntimeException('The event time expression scope changed during synchronization.');
            }

            $key = [
                'event_id' => $resolved['event_id'],
                'event_occurrence_id' => $resolved['occurrence_id'],
                'event_session_id' => $resolved['session_id'],
                'anchor_type' => $anchorType,
            ];

            $rows = EventTimeExpression::query()->where($key)->orderBy('id')->lockForUpdate()->get();

            if ($data === null) {
                foreach ($rows as $row) {
                    if (! $row->delete()) {
                        throw new RuntimeException('Event time expression deletion was cancelled.');
                    }
                }

                return null;
            }

            if ($rows->count() > 1) {
                throw new RuntimeException('Multiple time expressions match the same event scope and anchor.');
            }

            $expression = $rows->first() ?? new EventTimeExpression($key);
            $expression->fill([
                'time_mode' => $data->timeMode,
                'anchor_code' => $data->anchorCode,
                'relation' => $data->relation,
                'offset_minutes' => $data->offsetMinutes,
                'display_label' => $data->displayLabel,
                'resolver_class' => $data->resolverClass,
                'resolved_at' => CarbonImmutable::now(),
            ]);

            if ($data->metadata !== null) {
                $expression->metadata = array_replace($expression->metadata ?? [], $data->metadata);
            }

            if ($data->resolvedStartsAt !== null) {
                $expression->resolved_starts_at = CarbonImmutable::instance($data->resolvedStartsAt);
            }

            if (! $expression->save()) {
                throw new RuntimeException('Event time expression persistence was cancelled.');
            }

            return (string) $expression->getKey();
        });
    }
}
