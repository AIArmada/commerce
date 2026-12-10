<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Changes\Queries;

use AIArmada\Events\Features\Changes\Api\ChangesApi;
use AIArmada\Events\Platform\ModelResolver;

final class EloquentChangesApi implements ChangesApi
{
    public function changeLogModelClass(): string
    {
        return ModelResolver::changeLogClass();
    }
}
