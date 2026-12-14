<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Contracts;

use AIArmada\Affiliates\Data\CommissionPayerContext;

interface CommissionPayerResolver
{
    public function resolve(CommissionPayerContext $context): string;
}
