<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Authorization;

use AIArmada\CommerceSupport\Authorization\Contracts\DescribesPermission;

enum CashierChipPermission: string implements DescribesPermission
{
    case ViewDashboard = 'cashier-chip.viewDashboard';
    case SyncCustomers = 'cashier-chip.syncCustomers';

    public function label(): string
    {
        return match ($this) {
            self::ViewDashboard => 'View billing dashboard',
            self::SyncCustomers => 'Sync customers',
        };
    }
}
