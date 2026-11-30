<?php

declare(strict_types=1);

namespace AIArmada\Tax\Data;

final readonly class CountryTaxZoneData
{
    /** @param list<string> $areaIds */
    public function __construct(
        public string $id,
        public string $code,
        public ?string $countryCode,
        public ?string $stateId,
        public array $areaIds,
    ) {}
}
