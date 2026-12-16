<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use Carbon\CarbonImmutable;

final readonly class CustomerAssignmentRecord
{
    public function __construct(
        public string $id,
        public string $affiliateId,
        public ?string $programId,
        public string $customerType,
        public string $customerId,
        public string $status,
        public CarbonImmutable $assignedAt,
        public ?CarbonImmutable $expiresAt,
        public ?int $conversionLimit,
        public int $conversionsUsed,
        public ?string $ownerType,
        public ?string $ownerId,
    ) {}

    public static function fromModel(AffiliateCustomerAssignment $assignment): self
    {
        return new self(
            id: (string) $assignment->getKey(),
            affiliateId: (string) $assignment->affiliate_id,
            programId: $assignment->program_id,
            customerType: (string) $assignment->customer_type,
            customerId: (string) $assignment->customer_id,
            status: (string) $assignment->status,
            assignedAt: $assignment->assigned_at,
            expiresAt: $assignment->expires_at,
            conversionLimit: $assignment->conversion_limit,
            conversionsUsed: (int) $assignment->conversions_used,
            ownerType: $assignment->owner_type,
            ownerId: $assignment->owner_id === null ? null : (string) $assignment->owner_id,
        );
    }
}
