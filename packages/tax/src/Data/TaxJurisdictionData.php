<?php

declare(strict_types=1);

namespace AIArmada\Tax\Data;

final readonly class TaxJurisdictionData
{
    public function __construct(
        public string $id,
        public string $code,
        public string $level,
        public bool $requires_jurisdiction_confirmation,
        public bool $isAdditive,
    ) {}
}
