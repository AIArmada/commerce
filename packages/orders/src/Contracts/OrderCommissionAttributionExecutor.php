<?php

declare(strict_types=1);

namespace AIArmada\Orders\Contracts;

use AIArmada\Orders\Models\Order;
use Closure;

interface OrderCommissionAttributionExecutor
{
    /** @param Closure(Order): void $attribution */
    public function execute(Order $order, ?string $ownerType, ?string $ownerId, Closure $attribution): void;
}
