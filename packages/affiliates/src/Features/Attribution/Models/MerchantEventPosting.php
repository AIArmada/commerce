<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $commercial_key
 * @property string $identity_key
 * @property string $route
 * @property string|null $service_approval_hash
 */
final class MerchantEventPosting extends Model
{
    use HasUuids;

    protected $fillable = ['commercial_key', 'identity_key', 'route', 'service_approval_hash'];

    public function getTable(): string
    {
        return config('affiliates.database.tables.merchant_event_postings', 'affiliate_merchant_event_postings');
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Merchant event posting authority is immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Merchant event posting authority cannot be deleted.');
        });
    }
}
