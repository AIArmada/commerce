<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class PhysicalServicePaymentEvidence
{
    public function __construct(
        public string $provider,
        public string $providerEventId,
        public string $scopeReference,
        public string $externalReference,
        public string $eventType,
        public int $paidMinor,
        public int $eligibleMinor,
        public string $currency,
        public CarbonImmutable $occurredAt,
        public string $evidenceReference,
        public bool $settled,
        public ?VerifiedInvoiceAllocation $invoiceAllocation = null,
    ) {}
}
