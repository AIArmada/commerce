<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\Models;

use AIArmada\Affiliates\Features\Conversions\Api\BalanceSnapshot;
use AIArmada\Affiliates\Models\Concerns\ScopesByAffiliateOwner;
use AIArmada\Affiliates\Support\PayerReference;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $affiliate_id
 * @property string $payer_reference
 * @property string $currency
 * @property int $holding_minor
 * @property int $available_minor
 * @property int $lifetime_earnings_minor
 * @property int $minimum_payout_minor
 * @property int $payout_sequence
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateBalance extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasUuids;
    use LogsCommerceActivity;
    use ScopesByAffiliateOwner;

    protected $fillable = [
        'affiliate_id',
        'payer_reference',
        'currency',
        'holding_minor',
        'available_minor',
        'lifetime_earnings_minor',
        'minimum_payout_minor',
        'payout_sequence',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $balance): void {
            $balance->payer_reference = PayerReference::forRecord($balance->getAttribute('payer_reference'));
        });

        static::updating(function (self $balance): void {
            if ($balance->isDirty(['affiliate_id', 'payer_reference', 'currency'])) {
                throw new LogicException('Accounting balance identity is immutable.');
            }
        });
    }

    public function getTable(): string
    {
        return config('affiliates.database.tables.balances', 'affiliate_balances');
    }

    public function toSnapshot(): BalanceSnapshot
    {
        return new BalanceSnapshot(
            (string) $this->getKey(),
            $this->affiliate_id,
            $this->currency,
            $this->holding_minor,
            $this->available_minor,
            $this->lifetime_earnings_minor,
            $this->minimum_payout_minor,
            $this->payout_sequence,
            $this->payer_reference,
        );
    }

    public function getTotalBalanceMinor(): int
    {
        return $this->holding_minor + $this->available_minor;
    }

    public function canRequestPayout(): bool
    {
        return $this->available_minor > 0 && $this->available_minor >= $this->minimum_payout_minor;
    }

    public function formatHolding(): string
    {
        return $this->formatAmount($this->holding_minor);
    }

    public function formatAvailable(): string
    {
        return $this->formatAmount($this->available_minor);
    }

    public function formatLifetimeEarnings(): string
    {
        return $this->formatAmount($this->lifetime_earnings_minor);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'holding_minor' => 'integer',
            'available_minor' => 'integer',
            'lifetime_earnings_minor' => 'integer',
            'minimum_payout_minor' => 'integer',
            'payout_sequence' => 'integer',
        ];
    }

    private function formatAmount(int $amountMinor): string
    {
        return MoneyFormatter::decimalFromMinor($amountMinor, $this->currency);
    }

    protected function getActivityLogName(): string
    {
        return 'affiliates';
    }
}
