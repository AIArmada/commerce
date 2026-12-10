<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Queries;

use AIArmada\Events\Features\Taxonomy\Actions\AttachClassificationToEventAction;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventClassificationAction;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTaxonomyAction;
use AIArmada\Events\Features\Taxonomy\Actions\ManageEventTermAction;
use AIArmada\Events\Features\Taxonomy\Api\TaxonomyApi;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;

final readonly class EloquentTaxonomyApi implements TaxonomyApi
{
    public function __construct(
        private ManageEventTaxonomyAction $taxonomies,
        private ManageEventTermAction $terms,
        private ManageEventClassificationAction $classifications,
        private AttachClassificationToEventAction $attachClassification,
    ) {}

    public function eventTaxonomyModelClass(): string
    {
        return EventTaxonomy::class;
    }

    public function eventTermModelClass(): string
    {
        return EventTerm::class;
    }

    public function saveEventTaxonomy(?string $taxonomyId, array $data, mixed $actor): string
    {
        return (string) $this->taxonomies->save($taxonomyId, $data, $actor)->getKey();
    }

    public function saveEventTerm(string $taxonomyId, ?string $termId, array $data, mixed $actor): string
    {
        return (string) $this->terms->save($taxonomyId, $termId, $data, $actor)->getKey();
    }

    public function deleteEventTerm(string $taxonomyId, string $termId, mixed $actor): bool
    {
        return $this->terms->delete($taxonomyId, $termId, $actor);
    }

    public function saveEventClassification(string $eventId, ?string $classificationId, array $data, mixed $actor): string
    {
        return (string) $this->classifications->save($eventId, $classificationId, $data, $actor)->getKey();
    }

    public function deleteEventClassification(string $eventId, string $classificationId, mixed $actor): bool
    {
        return $this->classifications->delete($eventId, $classificationId, $actor);
    }

    public function attachClassificationToEvent(string $eventId, array $data): string
    {
        return $this->attachClassification->handle($eventId, $data);
    }
}
