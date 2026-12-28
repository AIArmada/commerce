<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $billable_type
 * @property string|int $billable_id
 * @property string $purchase_id
 * @property string $event
 * @property int $amount_minor
 * @property CarbonImmutable|null $processed_at
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ProcessedPurchase extends Model
{
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected static string $ownerScopeConfigKey = 'cashier-chip.owner';

    protected $fillable = [
        'billable_type',
        'billable_id',
        'purchase_id',
        'event',
        'amount_minor',
        'processed_at',
    ];

    public function getTable(): string
    {
        $tables = config('cashier-chip.database.tables', []);
        $prefix = config('cashier-chip.database.table_prefix', 'cashier_chip_');

        return $tables['processed_purchases'] ?? $prefix . 'processed_purchases';
    }

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'processed_at' => 'immutable_datetime',
        ];
    }
}
