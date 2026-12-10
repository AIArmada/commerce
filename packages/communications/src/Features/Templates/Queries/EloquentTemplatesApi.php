<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Templates\Queries;

use AIArmada\Communications\Features\Templates\Api\TemplatesApi;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplate;
use AIArmada\Communications\Features\Templates\Models\CommunicationTemplateVersion;
use Illuminate\Database\Eloquent\Model;

final readonly class EloquentTemplatesApi implements TemplatesApi
{
    /** @return class-string<Model> */
    public function templateModelClass(): string
    {
        return CommunicationTemplate::class;
    }

    /** @return class-string<Model> */
    public function versionModelClass(): string
    {
        return CommunicationTemplateVersion::class;
    }
}
