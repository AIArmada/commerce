<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface ConversionDecisionReader
{
    public function decisionFor(string $conversionId, ?string $affiliateId = null): ?ConversionDecisionRecord;

    /**
     * Deterministically replay the stored decision inputs.
     *
     * @return array{hash_matches: bool, commission_matches: bool, expected_commission_minor: int|null, stored_commission_minor: int|null}
     */
    public function replay(string $conversionId): array;
}
