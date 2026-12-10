<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Catalog\Api;

interface CatalogWriteApi
{
    public function createEventFromSubmission(EventCreationData $data): string;
}
