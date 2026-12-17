<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiary;
use Carbon\CarbonImmutable;

interface ConversionPricingContextReader
{
    /**
     * Build the rule-matching pricing context for a conversion from the
     * authoritative classification evidence carried by the payload.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function build(ConversionBeneficiary $affiliate, array $payload, string $conversionType, string $eventType, ?string $customerType, ?string $customerId, ?string $programId, CarbonImmutable $occurredAt): array;

    public function orderEvidence(?string $ownerType, ?string $ownerId, ?string $customerType, ?string $customerId, string $orderId, CarbonImmutable $occurredAt, int $connectionIdentity): ConversionClassificationEvidence;
}
