<?php

declare(strict_types=1);

namespace AIArmada\Tax\Data;

final readonly class CountryTaxRateData
{
    public function __construct(
        public string $id,
        public string $name,
        public string $taxClass,
        public int | float $rate,
        public bool $isCompound,
        public bool $isShipping,
        public int $priority,
    ) {}
}
