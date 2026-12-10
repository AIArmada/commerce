<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Queries;

use AIArmada\Communications\Features\RecipientRouting\Api\RecipientRoutingApi;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;

final readonly class EloquentRecipientRoutingApi implements RecipientRoutingApi
{
    public function preferenceModelClass(): string
    {
        return CommunicationPreference::class;
    }
}
