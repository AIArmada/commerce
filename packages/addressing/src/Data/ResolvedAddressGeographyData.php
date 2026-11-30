<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Data;

final readonly class ResolvedAddressGeographyData
{
    /**
     * @param  list<string>  $areaIds  Active explicitly assigned areas and their containing ancestors
     */
    public function __construct(
        public string $countryId,
        public string $countryCode,
        public ?string $stateId,
        public array $areaIds,
        public ?string $stateCode = null,
    ) {}
}
