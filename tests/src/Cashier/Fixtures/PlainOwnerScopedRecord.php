<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Cashier\Fixtures;

use AIArmada\CommerceSupport\Traits\HasOwner;
use Illuminate\Database\Eloquent\Model;

final class PlainOwnerScopedRecord extends Model
{
    use HasOwner;

    protected $table = 'plain_owner_scoped_records';

    protected $guarded = [];
}
