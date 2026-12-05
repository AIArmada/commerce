<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentCashierChip\Fixtures;

use AIArmada\CashierChip\Billing\Billable;
use AIArmada\CashierChip\Billing\BillableModel;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable implements BillableModel
{
    use Billable;
    use HasUuids;

    protected $guarded = [];

    protected $casts = [
        'trial_ends_at' => 'datetime',
    ];
}
