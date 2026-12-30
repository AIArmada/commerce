<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CloneTaxonomyScopeAction
{
    public function __construct(private readonly CatalogApi $catalog) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function cloneForScope(
        string $sourceScopeType,
        string $sourceScopeId,
        string $targetScopeType,
        string $targetScopeId,
        array $options = [],
    ): void {
        if ($sourceScopeType !== $targetScopeType) {
            throw new InvalidArgumentException('Classification scopes can only be cloned between the same scope type.');
        }

        if ($sourceScopeId === $targetScopeId) {
            throw new InvalidArgumentException('Cannot clone a scope into itself.');
        }

        $source = $this->catalog->resolveScope($sourceScopeType, $sourceScopeId);
        $target = $this->catalog->resolveScope($targetScopeType, $targetScopeId);

        if ($source === null || $target === null) {
            throw new InvalidArgumentException('Both clone scopes must exist in the current owner scope.');
        }

        $publicOnly = $options['public_only'] ?? false;
        $excluded = $publicOnly ? ['id', 'created_at', 'updated_at', 'metadata', 'notes'] : ['id', 'created_at', 'updated_at'];

        DB::transaction(function () use ($source, $target, $excluded): void {
            $classifications = EventClassification::query()
                ->where('event_id', $source->eventId)
                ->where('event_occurrence_id', $source->occurrenceId)
                ->where('event_session_id', $source->sessionId);
            $references = (clone $classifications)->get(['id', 'event_taxonomy_id', 'event_term_id'])->keyBy('id');

            $taxonomyIds = $references->pluck('event_taxonomy_id')->filter()->unique()->values()->all();
            $termIds = $references->pluck('event_term_id')->filter()->unique()->values()->all();

            if ($taxonomyIds !== []) {
                EventTaxonomy::query()->whereKey($taxonomyIds)->orderBy('id')->lockForUpdate()->get();
            }

            if ($termIds !== []) {
                EventTerm::query()->whereKey($termIds)->orderBy('id')->lockForUpdate()->get();
            }

            foreach (array_chunk($references->modelKeys(), 200) as $classificationIds) {
                foreach ((clone $classifications)->whereKey($classificationIds)->get() as $classification) {
                    $reference = $references->get($classification->getKey());

                    if ($reference === null
                        || $classification->event_taxonomy_id !== $reference->event_taxonomy_id
                        || $classification->event_term_id !== $reference->event_term_id) {
                        continue;
                    }

                    $replica = $classification->replicate($excluded);
                    $replica->setAttribute('event_id', $target->eventId);
                    $replica->setAttribute('event_occurrence_id', $target->occurrenceId);
                    $replica->setAttribute('event_session_id', $target->sessionId);
                    $replica->save();
                }
            }
        });
    }
}
