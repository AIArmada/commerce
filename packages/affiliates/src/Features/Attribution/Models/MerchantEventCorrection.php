<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $identity_key
 * @property string $reference_key
 * @property string $original_identity_key
 * @property string $terms_hash
 * @property string $route
 */
final class MerchantEventCorrection extends Model
{
    use HasUuids;

    protected $fillable = ['identity_key', 'reference_key', 'original_identity_key', 'terms_hash', 'route'];

    public function getTable(): string
    {
        return config('affiliates.database.tables.merchant_event_corrections', 'affiliate_merchant_event_corrections');
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Verified merchant correction claims are immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Verified merchant correction claims cannot be deleted.');
        });
    }
}
