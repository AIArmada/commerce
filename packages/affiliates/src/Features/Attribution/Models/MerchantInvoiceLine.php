<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @property string $id
 * @property string $line_key
 * @property string $currency
 * @property int $eligible_minor
 * @property int $claimed_minor
 */
final class MerchantInvoiceLine extends Model
{
    use HasUuids;

    protected $fillable = ['line_key', 'currency', 'eligible_minor', 'claimed_minor'];

    public function getTable(): string
    {
        return config('affiliates.database.tables.merchant_invoice_lines', 'affiliate_merchant_invoice_lines');
    }

    protected function casts(): array
    {
        return ['eligible_minor' => 'integer', 'claimed_minor' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $line): void {
            if ($line->isDirty(['line_key', 'currency', 'eligible_minor'])
                || $line->claimed_minor < (int) $line->getOriginal('claimed_minor')
                || $line->claimed_minor > $line->eligible_minor) {
                throw new LogicException('Verified invoice line claims must preserve the immutable eligible basis.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Verified invoice line claims cannot be deleted.');
        });
    }
}
