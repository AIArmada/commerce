<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Taxonomy\Api;

interface TaxonomyApi
{
    public function eventTaxonomyModelClass(): string;

    public function eventTermModelClass(): string;

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveEventTaxonomy(?string $taxonomyId, array $data, mixed $actor): string;

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveEventTerm(string $taxonomyId, ?string $termId, array $data, mixed $actor): string;

    public function deleteEventTerm(string $taxonomyId, string $termId, mixed $actor): bool;

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveEventClassification(string $eventId, ?string $classificationId, array $data, mixed $actor): string;

    public function deleteEventClassification(string $eventId, string $classificationId, mixed $actor): bool;

    /**
     * @param  array<string, mixed>  $data
     */
    public function attachClassificationToEvent(string $eventId, array $data): string;
}
