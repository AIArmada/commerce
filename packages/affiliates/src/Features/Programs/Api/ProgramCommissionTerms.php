<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use AIArmada\Affiliates\Enums\CommissionType;

final readonly class ProgramCommissionTerms
{
    public function __construct(
        public CommissionType $type,
        public int $value,
        public string $currency,
        public bool $active,
    ) {}
}
