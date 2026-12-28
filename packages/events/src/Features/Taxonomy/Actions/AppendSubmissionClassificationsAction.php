<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Actions;

use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Events\Platform\EventScopeWriteLock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class AppendSubmissionClassificationsAction
{
    private const int MAX_CLASSIFICATIONS = 100;

    public function __construct(private EventScopeWriteLock $scopeLock) {}

    /** @param array<int, mixed> $classifications */
    public function handle(Event $event, array $classifications): void
    {
        if ($classifications === []) {
            return;
        }

        if (count($classifications) > self::MAX_CLASSIFICATIONS) {
            throw new InvalidArgumentException('Submission classifications may contain at most 100 entries.');
        }

        $relation = $event->classifications();
        $connection = $event->getConnection();

        if ($relation->getRelated()->getConnection() !== $connection) {
            throw new RuntimeException('Submission classifications require a shared database connection.');
        }

        foreach ([EventTaxonomy::class, EventTerm::class] as $class) {
            if ((new $class)->getConnection() !== $connection) {
                throw new RuntimeException('Submission classifications require a shared database connection.');
            }
        }

        $references = [];

        foreach (array_values($classifications) as $attributes) {
            if (! is_array($attributes)) {
                throw new InvalidArgumentException('Submission classifications must be arrays.');
            }

            if (($attributes['event_occurrence_id'] ?? null) !== null || ($attributes['event_session_id'] ?? null) !== null) {
                throw new InvalidArgumentException('Submission classifications must belong to the new event, not an existing occurrence or session.');
            }

            $taxonomyId = $attributes['event_taxonomy_id'] ?? null;
            $termId = $attributes['event_term_id'] ?? null;

            if (! is_string($taxonomyId) || ! Str::isUuid($taxonomyId)
                || ! is_string($termId) || ! Str::isUuid($termId)) {
                throw new InvalidArgumentException('Submission classifications require existing taxonomy and term references.');
            }

            $isPrimary = $attributes['is_primary'] ?? false;

            if (! is_bool($isPrimary)) {
                throw new InvalidArgumentException('Submission classification is_primary must be a boolean.');
            }

            $weight = $attributes['weight'] ?? null;

            if ($weight !== null && ! is_int($weight)) {
                throw new InvalidArgumentException('Submission classification weight must be an integer or null.');
            }

            $sortOrder = $attributes['sort_order'] ?? 0;

            if (! is_int($sortOrder) || $sortOrder < 0) {
                throw new InvalidArgumentException('Submission classification sort_order must be a non-negative integer.');
            }

            $metadata = $attributes['metadata'] ?? null;

            if ($metadata !== null && ! is_array($metadata)) {
                throw new InvalidArgumentException('Submission classification metadata must be an array or null.');
            }

            $references[] = [
                'taxonomy_id' => $taxonomyId,
                'term_id' => $termId,
                'is_primary' => $isPrimary,
                'weight' => $weight,
                'sort_order' => $sortOrder,
                'metadata' => $metadata,
            ];
        }

        $taxonomyIds = array_values(array_unique(array_column($references, 'taxonomy_id')));
        $termIds = array_values(array_unique(array_column($references, 'term_id')));

        $this->scopeLock->handle($event);

        /** @var Collection<string, EventTaxonomy> $taxonomies */
        $taxonomies = EventTaxonomy::query()
            ->whereKey($taxonomyIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (EventTaxonomy $taxonomy): string => (string) $taxonomy->getKey());

        /** @var Collection<string, EventTerm> $terms */
        $terms = EventTerm::query()
            ->whereKey($termIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(static fn (EventTerm $term): string => (string) $term->getKey());

        foreach ($references as $reference) {
            $taxonomy = $taxonomies->get($reference['taxonomy_id']);
            $term = $terms->get($reference['term_id']);

            if (! $taxonomy instanceof EventTaxonomy || ! $term instanceof EventTerm
                || (string) $term->event_taxonomy_id !== (string) $taxonomy->getKey()) {
                throw new InvalidArgumentException('Submission classifications require an existing taxonomy and term.');
            }

            $classification = $relation->create([
                'event_taxonomy_id' => $taxonomy->getKey(),
                'event_term_id' => $term->getKey(),
                'taxonomy_code' => $taxonomy->code,
                'term_code' => $term->code,
                'is_primary' => $reference['is_primary'],
                'weight' => $reference['weight'],
                'sort_order' => $reference['sort_order'],
                'metadata' => $reference['metadata'],
            ]);

            if (! $classification->exists) {
                throw new RuntimeException('Event classification persistence was cancelled.');
            }
        }
    }
}
