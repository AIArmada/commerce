<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Api;

use AIArmada\Orders\Events\CommissionAttributionRequired;

interface OrderCommissionPipeline
{
    public function handle(CommissionAttributionRequired $event): void;
}
