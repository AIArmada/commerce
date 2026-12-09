<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Catalog\Models\EventLanguage;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Platform\EventScopeResolver;
use InvalidArgumentException;
use RuntimeException;

/**
 * Replace the language rows owned by one event, occurrence, or session scope.
 *
 * Rows outside the given scope are never touched.
 */
final readonly class SyncEventLanguagesAction
{
    /**
     * @param  Event|EventOccurrence|EventSession  $scope  Scope that owns the synced rows.
     * @param  list<string>  $languageCodes  Language codes in display order.
     * @param  array<string, mixed>|null  $metadata  Metadata stored on every synced row.
     */
    public function handle(
        Event | EventOccurrence | EventSession $scope,
        array $languageCodes,
        string $usageType = 'primary',
        ?array $metadata = null,
    ): int {
        if ($usageType === '') {
            throw new InvalidArgumentException('Language usage type must be a non-empty string.');
        }

        $codes = [];

        foreach ($languageCodes as $code) {
            if (! is_string($code) || mb_trim($code) === '') {
                throw new InvalidArgumentException('Each language code must be a non-empty string.');
            }

            $codes[] = mb_trim($code);
        }

        $codes = array_values(array_unique($codes));

        $connection = $scope->getConnection();
        if ((new EventLanguage)->getConnection() !== $connection) {
            throw new RuntimeException('Event languages and their scope must share a database connection.');
        }

        return $connection->transaction(function () use ($scope, $codes, $usageType, $metadata): int {
            $resolved = EventScopeResolver::resolve($scope);
            $locked = $scope->newQuery()->whereKey($scope->getKey())->lockForUpdate()->firstOrFail();
            if ($resolved !== EventScopeResolver::resolve($locked)) {
                throw new RuntimeException('The event language scope changed during synchronization.');
            }

            $eventId = $resolved['event_id'];
            $occurrenceId = $resolved['occurrence_id'];
            $sessionId = $resolved['session_id'];

            $query = EventLanguage::query()->where('event_id', $eventId);

            if ($occurrenceId === null) {
                $query->whereNull('event_occurrence_id');
            } else {
                $query->where('event_occurrence_id', $occurrenceId);
            }

            if ($sessionId === null) {
                $query->whereNull('event_session_id');
            } else {
                $query->where('event_session_id', $sessionId);
            }

            $query->delete();

            foreach ($codes as $index => $code) {
                $language = new EventLanguage([
                    'event_id' => $eventId,
                    'event_occurrence_id' => $occurrenceId,
                    'event_session_id' => $sessionId,
                    'language_code' => $code,
                    'usage_type' => $usageType,
                    'is_primary' => $index === 0,
                    'sort_order' => $index,
                    'metadata' => $metadata,
                ]);
                if (! $language->save()) {
                    throw new RuntimeException('Event language persistence was cancelled.');
                }
            }

            return count($codes);
        });
    }
}
