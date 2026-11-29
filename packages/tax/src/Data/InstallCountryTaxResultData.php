<?php

declare(strict_types=1);

namespace AIArmada\Tax\Data;

final readonly class InstallCountryTaxResultData
{
    public function __construct(
        public string $countryCode,
        public int $classesCreated,
        public int $classesSkipped,
        public int $zonesCreated,
        public int $zonesSkipped,
        public int $ratesCreated,
        public int $ratesSkipped,
    ) {}
}
