<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\PriorAffiliateConversionReader;
use Carbon\CarbonImmutable;

final readonly class NullPriorAffiliateConversionReader implements PriorAffiliateConversionReader
{
    public function hasPriorAffiliateConversion(?string $ownerType, ?string $ownerId, string $customerType, string $customerId, ?string $programId, CarbonImmutable $occurredAt, int $connectionIdentity): bool
    {
        return false;
    }
}
