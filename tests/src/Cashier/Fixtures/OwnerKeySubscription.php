<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Cashier\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class OwnerKeySubscription extends Model
{
    protected $table = 'owner_key_subscriptions';

    protected $guarded = [];

    public function billable(): BelongsTo
    {
        return $this->belongsTo(OwnerScopedBillableUser::class, 'billable_email', 'email');
    }
}
