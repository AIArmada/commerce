<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $identity_key
 * @property string $terms_hash
 * @property string|null $allocation_key
 */
final class MerchantEventIdentity extends Model
{
    use HasUuids;

    protected $fillable = ['identity_key', 'terms_hash', 'allocation_key'];

    public function getTable(): string
    {
        return config('affiliates.database.tables.merchant_event_identities', 'affiliate_merchant_event_identities');
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Verified merchant event identity claims are immutable.');
        });

        static::deleting(static function (): never {
            throw new LogicException('Verified merchant event identity claims cannot be deleted.');
        });
    }
}
