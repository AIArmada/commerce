<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Signals\Fixtures;

use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

final class SignalBillable extends User
{
    use HasOwner;
    use HasUuids;

    protected $table = 'signal_billables';

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return OwnerScopeConfigFactory::fromConfig('signals.owner');
    }
}
