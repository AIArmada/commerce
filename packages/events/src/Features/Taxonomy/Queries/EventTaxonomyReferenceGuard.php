<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Queries;

use AIArmada\Events\Features\Taxonomy\Models\EventClassification;
use Illuminate\Validation\ValidationException;

final class EventTaxonomyReferenceGuard
{
    /**
     * @param  list<string>  $termIds
     */
    public function assertUnreferenced(?string $taxonomyId, array $termIds, string $field): void
    {
        $referenced = EventClassification::query()
            ->withoutOwnerScope()
            ->where(static function ($query) use ($taxonomyId, $termIds): void {
                if ($taxonomyId !== null) {
                    $query->where('event_taxonomy_id', $taxonomyId);
                }

                if ($termIds !== []) {
                    if ($taxonomyId === null) {
                        $query->whereIn('event_term_id', $termIds);
                    } else {
                        $query->orWhereIn('event_term_id', $termIds);
                    }
                }
            })
            ->exists();

        if ($referenced) {
            throw ValidationException::withMessages([
                $field => 'This shared catalog entry is referenced by event classifications and cannot be deleted.',
            ]);
        }
    }
}
