<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

interface ConversionAttributionMaintenance
{
    /** @param list<string> $attributionIds */
    public function assertUnreferenced(array $attributionIds, int $connectionIdentity): void;

    /** @param list<string> $attributionIds */
    public function detachAttributions(array $attributionIds, int $connectionIdentity): void;
}
