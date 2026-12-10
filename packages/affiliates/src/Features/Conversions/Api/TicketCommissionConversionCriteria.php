<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

final readonly class TicketCommissionConversionCriteria
{
    public function __construct(
        public ?string $ownerType,
        public ?string $ownerId,
        public string $affiliateId,
        public string $attributionId,
        public string $programId,
        public string $externalReference,
        public string $subjectType,
        public string $subjectKey,
        public string $orderId,
        public string $registrationId,
        public string $orderItemId,
    ) {}
}
