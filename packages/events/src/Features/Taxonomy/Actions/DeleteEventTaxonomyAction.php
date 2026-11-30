<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Taxonomy\Models\EventTermPolicy;
use AIArmada\Events\Features\Taxonomy\Queries\EventTaxonomyHierarchyService;
use AIArmada\Events\Features\Taxonomy\Queries\EventTaxonomyReferenceGuard;
use Illuminate\Support\Facades\DB;

final readonly class DeleteEventTaxonomyAction
{
    public function __construct(
        private EventTaxonomyReferenceGuard $references,
    ) {}

    public function handle(EventTaxonomy $taxonomy): bool
    {
        $deleted = DB::transaction(function () use ($taxonomy): bool {
            EventTaxonomy::query()->whereKey($taxonomy->getKey())->lockForUpdate()->firstOrFail();

            $termIds = EventTerm::query()
                ->where('event_taxonomy_id', $taxonomy->getKey())
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            $this->references->assertUnreferenced((string) $taxonomy->getKey(), array_values($termIds), 'taxonomy_id');

            if ($termIds !== []) {
                EventTermPolicy::query()->whereIn('event_term_id', $termIds)->delete();
                EventTerm::query()->whereKey($termIds)->delete();
            }

            return (bool) EventTaxonomy::query()->whereKey($taxonomy->getKey())->delete();
        });

        if ($deleted) {
            $taxonomy->exists = false;
            EventTaxonomyHierarchyService::flushRequestCache();
        }

        return $deleted;
    }
}
