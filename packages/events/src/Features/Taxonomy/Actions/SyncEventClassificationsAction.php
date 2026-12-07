<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Contracts\EventSearchIndexer;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Platform\EventScopeWriteLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

final class SyncEventClassificationsAction
{
    public function __construct(
        private readonly EventSearchIndexer $indexer,
        private readonly EnsureEventTaxonomyTermAction $terms,
        private readonly EventScopeWriteLock $scopeLock,
    ) {}

    /**
     * @param  array<string, list<mixed>>  $taxonomyValues
     * @param  array<string, array{name?: string, description?: string|null, is_hierarchical?: bool, is_active?: bool}>  $taxonomyDefinitions
     * @param  list<mixed>  $explicitTermIds
     */
    public function handle(
        Model $scope,
        array $taxonomyValues,
        array $taxonomyDefinitions = [],
        array $explicitTermIds = [],
    ): int {
        $connection = $scope->getConnection();

        foreach ([EventClassification::class, EventTaxonomy::class, EventTerm::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Classification synchronization requires a shared database connection.');
            }
        }

        $synced = $connection->transaction(function () use ($scope, $taxonomyValues, $taxonomyDefinitions, $explicitTermIds): int {
            $resolved = $this->scopeLock->handle($scope);
            $eventId = $resolved['event_id'];
            $occurrenceId = $resolved['occurrence_id'];
            $sessionId = $resolved['session_id'];
            $termIds = $this->resolveTermIds($taxonomyValues, $taxonomyDefinitions, $explicitTermIds);

            if ($termIds->isNotEmpty()) {
                $taxonomyIds = EventTerm::query()
                    ->whereIn('id', $termIds->all())
                    ->pluck('event_taxonomy_id')
                    ->unique()
                    ->values()
                    ->all();

                EventTaxonomy::query()
                    ->whereKey($taxonomyIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
            }

            $delete = EventClassification::query()->where('event_id', $eventId);

            if ($occurrenceId === null) {
                $delete->whereNull('event_occurrence_id');
            } else {
                $delete->where('event_occurrence_id', $occurrenceId);
            }

            if ($sessionId === null) {
                $delete->whereNull('event_session_id');
            } else {
                $delete->where('event_session_id', $sessionId);
            }

            $delete->delete();

            if ($termIds->isEmpty()) {
                return 0;
            }

            /** @var Collection<string, EventTerm> $terms */
            $terms = EventTerm::query()
                ->whereIn('id', $termIds->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (EventTerm $term): string => (string) $term->getKey());

            /** @var Collection<string, EventTaxonomy> $taxonomies */
            $taxonomies = EventTaxonomy::query()
                ->whereIn('id', $terms->map(fn (EventTerm $term): string => (string) $term->event_taxonomy_id)->unique()->all())
                ->get()
                ->keyBy(fn (EventTaxonomy $taxonomy): string => (string) $taxonomy->getKey());

            $synced = 0;

            foreach ($termIds as $sort => $termId) {
                $term = $terms->get((string) $termId);

                if (! $term instanceof EventTerm) {
                    continue;
                }

                $classification = EventClassification::query()->create([
                    'event_id' => $eventId,
                    'event_occurrence_id' => $occurrenceId,
                    'event_session_id' => $sessionId,
                    'event_taxonomy_id' => $term->event_taxonomy_id,
                    'event_term_id' => $term->getKey(),
                    'taxonomy_code' => $taxonomies->get((string) $term->event_taxonomy_id)?->code,
                    'term_code' => $term->code,
                    'is_primary' => $sort === 0,
                    'weight' => $term->sort_order ?? $sort,
                    'sort_order' => $sort,
                ]);

                if (! $classification->exists) {
                    throw new RuntimeException('Event classification persistence was cancelled.');
                }

                $synced++;
            }

            return $synced;
        });

        $this->indexer->index($scope);

        return $synced;
    }

    /**
     * @param  array<string, list<mixed>>  $taxonomyValues
     * @param  array<string, array{name?: string, description?: string|null, is_hierarchical?: bool, is_active?: bool}>  $taxonomyDefinitions
     * @param  list<mixed>  $explicitTermIds
     * @return Collection<int, non-empty-string>
     */
    private function resolveTermIds(array $taxonomyValues, array $taxonomyDefinitions, array $explicitTermIds): Collection
    {
        $uuidValues = [];

        foreach ($taxonomyValues as $values) {
            foreach ($values as $value) {
                if (is_string($value) && Str::isUuid($value)) {
                    $uuidValues[] = $value;
                }
            }
        }

        /** @var Collection<string, EventTerm> $uuidTerms */
        $uuidTerms = $uuidValues === []
            ? new Collection
            : EventTerm::query()
                ->whereIn('id', array_unique($uuidValues))
                ->get()
                ->keyBy(fn (EventTerm $term): string => (string) $term->getKey());

        $termIds = new Collection;

        foreach ($taxonomyValues as $taxonomyCode => $values) {
            $definition = $taxonomyDefinitions[$taxonomyCode] ?? [];
            $taxonomy = $this->terms->ensureTaxonomy($taxonomyCode, $definition);

            foreach ($values as $value) {
                if (is_string($value) && Str::isUuid($value)) {
                    $term = $uuidTerms->get($value);

                    if ($term instanceof EventTerm && (string) $term->event_taxonomy_id === (string) $taxonomy->getKey()) {
                        $termIds->push($term->getKey());
                    }

                    continue;
                }

                $name = is_string($value) ? mb_trim($value) : '';

                if ($name === '') {
                    continue;
                }

                $termIds->push($this->terms->ensureTerm($taxonomy, $name)->getKey());
            }
        }

        return $termIds
            ->merge($explicitTermIds)
            ->filter(fn (mixed $id): bool => is_string($id) && Str::isUuid($id))
            ->unique()
            ->values();
    }
}
