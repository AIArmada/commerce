<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Ledger\Models;

use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Database\Factories\MerchantStatementFactory;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $site_id
 * @property string $statement_number
 * @property SettlementStatus $status
 * @property string $currency
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property int $leg_count
 * @property int $gross_revenue_minor
 * @property int $commission_minor
 * @property int $fee_minor
 * @property int $payout_minor
 * @property CarbonImmutable|null $issued_at
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $paid_at
 * @property int $received_minor
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class MerchantStatement extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'affiliate-network.owner';

    protected static function newFactory(): MerchantStatementFactory
    {
        return MerchantStatementFactory::new();
    }

    protected $attributes = ['received_minor' => 0];

    protected $fillable = [
        'owner_type',
        'owner_id',
        'site_id',
        'statement_number',
        'status',
        'currency',
        'period_start',
        'period_end',
        'leg_count',
        'gross_revenue_minor',
        'commission_minor',
        'fee_minor',
        'payout_minor',
        'issued_at',
        'due_at',
        'paid_at',
        'received_minor',
        'metadata',
    ];

    public function getTable(): string
    {
        $tables = config('affiliate-network.database.tables', []);
        $prefix = config('affiliate-network.database.table_prefix', 'affiliate_network_');

        return $tables['merchant_statements'] ?? $prefix . 'merchant_statements';
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(RelatedModelResolver::resolve('site'), 'site_id');
    }

    /**
     * @return HasMany<NetworkConversionLeg, $this>
     */
    public function legs(): HasMany
    {
        return $this->hasMany(NetworkConversionLeg::class, 'statement_id');
    }

    /** @return HasMany<MerchantPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(MerchantPayment::class, 'statement_id');
    }

    protected static function booted(): void
    {
        static::updating(function (self $statement): void {
            $previous = $statement->getOriginal('status');

            if ($previous !== SettlementStatus::Draft && $statement->isDirty(['owner_type', 'owner_id', 'site_id', 'statement_number', 'currency', 'period_start', 'period_end', 'leg_count', 'gross_revenue_minor', 'commission_minor', 'fee_minor', 'payout_minor', 'issued_at', 'due_at'])) {
                throw new LogicException('Issued merchant statement terms are immutable.');
            }

            if (in_array($previous, [SettlementStatus::Paid, SettlementStatus::Void], true) && $statement->isDirty(['status', 'paid_at', 'received_minor'])) {
                throw new LogicException('Terminal merchant statement settlement evidence is immutable.');
            }

            if ($statement->isDirty('received_minor') && $statement->verifiedReceiptTotal() !== $statement->received_minor) {
                throw new LogicException('Merchant statement received amount must equal verified receipts.');
            }

            if ($statement->status === SettlementStatus::Paid && $previous !== SettlementStatus::Paid
                && ($previous !== SettlementStatus::Issued || ! $statement->hasConfirmedPayment())) {
                throw new LogicException('Merchant statement settlement requires issued terms and valid payment evidence.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => SettlementStatus::class,
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'issued_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'leg_count' => 'integer',
            'received_minor' => 'integer',
            'gross_revenue_minor' => 'integer',
            'commission_minor' => 'integer',
            'fee_minor' => 'integer',
            'payout_minor' => 'integer',
            'metadata' => 'array',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    public function verifiedReceiptTotal(): ?int
    {
        $total = 0;

        foreach ($this->payments()->withoutOwnerScope()->cursor() as $payment) {
            if (! $payment->matchesStatement($this)) {
                return null;
            }

            $total += $payment->amount_minor;
        }

        return $total;
    }

    public function hasConfirmedPayment(): bool
    {
        return $this->status === SettlementStatus::Paid
            && $this->commission_minor > 0
            && $this->received_minor === $this->commission_minor
            && $this->paid_at !== null
            && ! $this->paid_at->isAfter(CarbonImmutable::now())
            && $this->verifiedReceiptTotal() === $this->received_minor;
    }

    public function toSummary(): MerchantStatementSummary
    {
        return new MerchantStatementSummary(
            id: (string) $this->getKey(),
            siteId: (string) $this->site_id,
            statementNumber: (string) $this->statement_number,
            status: $this->status,
            currency: (string) $this->currency,
            legCount: (int) $this->leg_count,
            grossRevenueMinor: (int) $this->gross_revenue_minor,
            commissionMinor: (int) $this->commission_minor,
            feeMinor: (int) $this->fee_minor,
            payoutMinor: (int) $this->payout_minor,
            issuedAt: $this->issued_at,
            dueAt: $this->due_at,
            paidAt: $this->paid_at,
            receivedMinor: $this->received_minor,
        );
    }
}
