<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Data;

use Carbon\CarbonImmutable;

/**
 * An externally-attributed conversion awaiting merchant books.
 *
 * The external system computed commission and currency; the merchant
 * ledger only persists, guards, and accounts. All math arrives resolved.
 */
final readonly class ExternalConversion
{
    public function __construct(
        public string $source,
        public string $sourceScope,
        public string $sourceRef,
        public string $affiliateId,
        public int $revenueMinor,
        public string $currency,
        public string $externalReference,
        public int $commissionMinor,
        public CarbonImmutable $occurredAt,
        /** @var array<string, mixed> */
        public array $metadata = [],
        public string $eventType = 'purchase',
        public ?string $programId = null,
        public ?string $affiliateLinkId = null,
        public ?string $affiliatePromotionCodeId = null,
        public ?string $participationGrantId = null,
        public ?string $acceptedLegId = null,
    ) {}
}
