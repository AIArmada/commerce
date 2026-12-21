<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Authorization;

use AIArmada\CommerceSupport\Authorization\Contracts\DescribesPermission;

enum CashierPermission: string implements DescribesPermission
{
    case ManageGateways = 'cashier.manageGateways';

    public function label(): string
    {
        return match ($this) {
            self::ManageGateways => 'Manage gateways',
        };
    }
}
