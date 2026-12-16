<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use Carbon\CarbonImmutable;

interface ConversionQualification
{
    /**
     * Record an authoritative qualification event (for example payment
     * capture or delivery) against a conversion. The first event wins;
     * later events for the same conversion are no-ops.
     */
    public function recordQualificationEvent(string $conversionId, string $event, ?CarbonImmutable $occurredAt = null): bool;

    public function placeHold(string $conversionId, string $reason): bool;

    public function releaseHold(string $conversionId): bool;
}
