<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Templates\Queries;

use AIArmada\Communications\Features\Templates\Api\TemplatesApi;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplate;

final readonly class EloquentTemplatesApi implements TemplatesApi
{
    public function templateModelClass(): string
    {
        return CommunicationTemplate::class;
    }
}
