<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;

final readonly class NullAuthoritativeConversionSource implements AuthoritativeConversionSource
{
    public function expectedSales(): iterable
    {
        return [];
    }
}
