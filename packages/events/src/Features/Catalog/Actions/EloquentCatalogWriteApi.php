<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Actions;

use AIArmada\Events\Features\Catalog\Api\CatalogWriteApi;
use AIArmada\Events\Features\Catalog\Api\EventCreationData;

final readonly class EloquentCatalogWriteApi implements CatalogWriteApi
{
    public function __construct(
        private readonly CreateEventFromSubmissionAction $createEventFromSubmission,
    ) {}

    public function createEventFromSubmission(EventCreationData $data): string
    {
        return $this->createEventFromSubmission->handle($data);
    }
}
