<?php

declare(strict_types=1);

namespace AIArmada\Tax\Data;

final readonly class CountryTaxZoneData
{
    /**
     * @param  list<string>  $countries
     * @param  list<string>  $states
     * @param  list<string>  $postcodes
     */
    public function __construct(
        public string $id,
        public string $code,
        public array $countries,
        public array $states,
        public array $postcodes,
    ) {}
}
