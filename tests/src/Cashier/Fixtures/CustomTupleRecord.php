<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Cashier\Fixtures;

use AIArmada\CommerceSupport\Data\OwnerScopeConfig;
use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Database\Eloquent\Model;

final class CustomTupleRecord extends Model
{
    use HasOwner;

    protected $table = 'custom_tuple_records';

    protected $guarded = [];

    public static function ownerScopeConfig(): OwnerScopeConfig
    {
        return new OwnerScopeConfig(
            enabled: true,
            ownerTypeColumn: 'tenant_type',
            ownerIdColumn: 'tenant_id',
        );
    }
}
