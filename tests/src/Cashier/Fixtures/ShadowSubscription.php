<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Cashier\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ShadowSubscription extends Model
{
    protected $table = 'shadow_subscriptions';

    protected $guarded = [];

    public function user(): BelongsTo
    {
        return $this->belongsTo(ShadowUser::class, 'user_id');
    }
}
