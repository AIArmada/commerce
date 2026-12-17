<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property string $id
 * @property string $conversion_id
 * @property string $order_line_key
 * @property string|null $sku
 * @property string|null $purchasable_type
 * @property string|null $purchasable_id
 * @property string|null $category
 * @property int $quantity
 * @property int $unit_price_minor
 * @property int $discount_minor
 * @property int $tax_minor
 * @property int $shipping_minor
 * @property int $basis_minor
 * @property int $commission_minor
 * @property bool $is_eligible
 * @property string|null $exclusion_reason
 * @property int|null $net_revenue_minor
 * @property int|null $margin_minor
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateConversionLine extends Model
{
    use HasUuids;

    protected $fillable = [
        'conversion_id',
        'order_line_key',
        'sku',
        'purchasable_type',
        'purchasable_id',
        'category',
        'quantity',
        'unit_price_minor',
        'discount_minor',
        'tax_minor',
        'shipping_minor',
        'basis_minor',
        'commission_minor',
        'is_eligible',
        'exclusion_reason',
        'net_revenue_minor',
        'margin_minor',
        'metadata',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price_minor' => 'integer',
        'discount_minor' => 'integer',
        'tax_minor' => 'integer',
        'shipping_minor' => 'integer',
        'basis_minor' => 'integer',
        'commission_minor' => 'integer',
        'is_eligible' => 'boolean',
        'net_revenue_minor' => 'integer',
        'margin_minor' => 'integer',
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.conversion_lines', 'affiliate_conversion_lines');
    }

    /** @return BelongsTo<AffiliateConversion, $this> */
    public function conversion(): BelongsTo
    {
        return $this->belongsTo(AffiliateConversion::class, 'conversion_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $line): void {
            if ($line->isDirty(['conversion_id', 'order_line_key'])) {
                throw new LogicException('Conversion line identity is immutable.');
            }

            if ($line->isDirty(['unit_price_minor', 'discount_minor', 'tax_minor', 'shipping_minor', 'basis_minor', 'commission_minor', 'is_eligible', 'quantity'])) {
                throw new LogicException('Conversion line original basis is immutable; refunds post compensating adjustments.');
            }
        });

        static::deleting(function (self $line): void {
            throw new LogicException('Conversion lines are financial evidence and cannot be deleted.');
        });
    }
}
