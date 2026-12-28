<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Features\Taxonomy\Models\EventTermPolicy;
use AIArmada\Events\Features\Taxonomy\Queries\EventTaxonomyHierarchyService;
use AIArmada\Events\Features\Taxonomy\Queries\EventTaxonomyReferenceGuard;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class DeleteEventTermAction
{
    public function __construct(
        private EventTaxonomyReferenceGuard $references,
    ) {}

    public function handle(EventTerm $term): bool
    {
        $deleted = DB::transaction(function () use ($term): bool {
            $termIds = $this->lockSubtree($term);

            $this->references->assertUnreferenced(null, $termIds, 'event_term_id');

            EventTermPolicy::query()->whereIn('event_term_id', $termIds)->delete();

            return (bool) EventTerm::query()->whereKey($termIds)->delete();
        });

        if ($deleted) {
            $term->exists = false;
            EventTaxonomyHierarchyService::flushRequestCache();
        }

        return $deleted;
    }

    /** @return list<string> */
    private function lockSubtree(EventTerm $term): array
    {
        EventTerm::query()->whereKey($term->getKey())->lockForUpdate()->firstOrFail();

        $termIds = [(string) $term->getKey()];
        $visited = [$termIds[0] => true];
        $frontier = $termIds;

        while ($frontier !== []) {
            $children = EventTerm::query()
                ->whereIn('parent_id', $frontier)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            foreach ($children as $childId) {
                if (isset($visited[$childId])) {
                    throw new RuntimeException('Cycle detected in event taxonomy hierarchy.');
                }

                $visited[$childId] = true;
                $termIds[] = $childId;
            }

            $frontier = $children;
        }

        return $termIds;
    }
}
