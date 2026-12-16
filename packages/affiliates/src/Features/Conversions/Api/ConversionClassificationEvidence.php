<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use InvalidArgumentException;

final readonly class ConversionClassificationEvidence
{
    public string $source;

    public ?string $evidenceReference;

    public function __construct(
        string $source,
        public PurchaseHistoryStatus $purchaseHistory,
        public ?RenewalEvidenceRecord $renewal = null,
        ?string $evidenceReference = null,
    ) {
        $source = mb_trim($source);

        if ($source === '') {
            throw new InvalidArgumentException('Conversion classification evidence requires a non-empty authoritative source.');
        }

        if ($evidenceReference !== null && mb_trim($evidenceReference) === '') {
            throw new InvalidArgumentException('Conversion classification evidence reference must be non-empty when present.');
        }

        $this->source = $source;
        $this->evidenceReference = $evidenceReference === null ? null : mb_trim($evidenceReference);
    }
}
