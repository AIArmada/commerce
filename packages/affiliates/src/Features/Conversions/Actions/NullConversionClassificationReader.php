<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Actions;

use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationEvidence;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationQuery;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionClassificationReader;

final readonly class NullConversionClassificationReader implements ConversionClassificationReader
{
    public function resolve(ConversionClassificationQuery $query): ?ConversionClassificationEvidence
    {
        return null;
    }
}
