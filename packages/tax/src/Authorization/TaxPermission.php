<?php

declare(strict_types=1);

namespace AIArmada\Tax\Authorization;

use AIArmada\CommerceSupport\Authorization\Contracts\DescribesPermission;

enum TaxPermission: string implements DescribesPermission
{
    case ManageSettings = 'tax.manageSettings';

    public function label(): string
    {
        return match ($this) {
            self::ManageSettings => 'Manage tax settings',
        };
    }
}
