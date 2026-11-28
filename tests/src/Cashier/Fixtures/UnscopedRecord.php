<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Cashier\Fixtures;

use Illuminate\Database\Eloquent\Model;

final class UnscopedRecord extends Model
{
    protected $table = 'unscoped_records';

    protected $guarded = [];
}
