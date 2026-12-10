<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Suppressions\Queries;

use AIArmada\Communications\Features\Suppressions\Api\SuppressionsApi;
use AIArmada\Communications\Features\Suppressions\Models\CommunicationSuppression;

final readonly class EloquentSuppressionsApi implements SuppressionsApi
{
    public function suppressionModelClass(): string
    {
        return CommunicationSuppression::class;
    }
}
