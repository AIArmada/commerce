<?php

declare(strict_types=1);

namespace AIArmada\Membership\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

abstract class MembershipPivot extends Pivot
{
    protected function casts(): array
    {
        return [
            'joined_at' => 'immutable_datetime',
        ];
    }
}
