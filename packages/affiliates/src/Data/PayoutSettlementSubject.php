<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Data;

final readonly class PayoutSettlementSubject
{
    public function __construct(
        public string $id,
        public ?string $operationId,
        public string $payerReference,
        public ?string $payeeType,
        public ?string $payeeId,
        public ?string $ownerType,
        public ?string $ownerId,
        public int $amountMinor,
        public string $currency,
        public int $conversionCount,
        public string $status,
        public ?string $operationStatus,
        public ?string $routeReference,
        public ?string $methodFingerprint,
        public ?string $externalReference,
        public ?string $leaseExpiresAt,
        public ?string $createdAt,
    ) {}

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this, JSON_THROW_ON_ERROR));
    }
}
