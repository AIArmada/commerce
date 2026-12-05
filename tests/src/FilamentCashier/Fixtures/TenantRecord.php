<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\FilamentCashier\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TenantRecord extends Model
{
    use HasUuids;

    protected $table = 'filament_cashier_tenant_records';

    protected $fillable = [
        'user_id',
        'name',
    ];

    /**
     * @return BelongsTo<TenantBillableUser, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(TenantBillableUser::class, 'user_id');
    }
}
