<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

interface AttributionConversionReader
{
    public function active(?string $attributionId, ?string $cartIdentifier, string $cartInstance, int $connectionIdentity, ?CarbonImmutable $asOf = null): ?AttributionConversionRecord;

    public function frozen(string $id, int $connectionIdentity): AttributionConversionRecord;

    public function forOutcome(string $id, int $connectionIdentity): AttributionConversionRecord;

    public function lockForOutcome(string $id, int $connectionIdentity): AttributionConversionRecord;

    public function lockForConversion(string $id, int $connectionIdentity): ?AttributionConversionRecord;

    public function forConversion(string $id, int $connectionIdentity): ?AttributionConversionRecord;

    public function lockForConversionById(string $id, int $connectionIdentity): ?AttributionConversionRecord;

    public function lockFrozen(string $id, int $connectionIdentity): AttributionConversionRecord;

    public function evidence(string $id, ?string $ownerType, ?string $ownerId, int $connectionIdentity): ?AttributionEvidence;
}
