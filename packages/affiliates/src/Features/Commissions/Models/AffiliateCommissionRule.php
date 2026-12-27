<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Models;

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Support\PercentageScale;
use AIArmada\Affiliates\Models\Concerns\ScopesByProgramOwner;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string|null $program_id
 * @property string $name
 * @property CommissionRuleType $rule_type
 * @property int $priority
 * @property array<string, mixed> $conditions
 * @property CommissionType $commission_type
 * @property int $commission_value
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $is_active
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class AffiliateCommissionRule extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasUuids;
    use LogsCommerceActivity;
    use ScopesByProgramOwner;

    protected $fillable = [
        'program_id',
        'name',
        'rule_type',
        'priority',
        'conditions',
        'commission_type',
        'commission_value',
        'starts_at',
        'ends_at',
        'is_active',
        'metadata',
    ];

    protected $casts = [
        'rule_type' => CommissionRuleType::class,
        'commission_type' => CommissionType::class,
        'priority' => 'integer',
        'commission_value' => 'integer',
        'conditions' => 'array',
        'starts_at' => 'immutable_datetime',
        'ends_at' => 'immutable_datetime',
        'is_active' => 'boolean',
        'metadata' => 'array',
    ];

    public function getTable(): string
    {
        return config('affiliates.database.tables.commission_rules', 'affiliate_commission_rules');
    }

    public function isActive(?CarbonImmutable $at = null): bool
    {
        $at ??= CarbonImmutable::now();

        if (! $this->is_active) {
            return false;
        }

        if ($this->starts_at && $this->starts_at->greaterThan($at)) {
            return false;
        }

        if ($this->ends_at && $this->ends_at->lessThan($at)) {
            return false;
        }

        return true;
    }

    public function scopeActive(Builder $query, ?CarbonImmutable $at = null): Builder
    {
        $at ??= CarbonImmutable::now();

        return $query->where('is_active', true)
            ->where(function ($q) use ($at): void {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at);
            })
            ->where(function ($q) use ($at): void {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', $at);
            });
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('priority', 'desc');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function matches(array $context, ?CarbonImmutable $at = null): bool
    {
        if (! $this->isActive($at)) {
            return false;
        }

        if ($this->rule_type === CommissionRuleType::FirstPurchase
            && ($context['is_first_purchase'] ?? null) !== true
            && ($context['first_purchase'] ?? null) !== true
            && ($context['is_first'] ?? null) !== true
            && ! in_array($context['purchase_type'] ?? null, ['first'], true)) {
            return false;
        }

        if ($this->rule_type === CommissionRuleType::Recurring
            && ($context['is_recurring'] ?? null) !== true
            && ($context['recurring'] ?? null) !== true
            && ($context['is_repeat_purchase'] ?? null) !== true
            && ($context['repeat_purchase'] ?? null) !== true
            && ($context['is_repeat'] ?? null) !== true
            && ($context['is_renewal'] ?? null) !== true
            && ($context['renewal'] ?? null) !== true
            && ! in_array($context['purchase_type'] ?? null, ['repeat', 'renewal'], true)) {
            return false;
        }

        $conditions = $this->conditions ?? [];

        foreach ($conditions as $field => $requirement) {
            if (! $this->evaluateCondition($field, $requirement, $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Calculate commission for a given amount.
     */
    public function calculateCommission(int $amountMinor): int
    {
        return match ($this->commission_type) {
            CommissionType::Percentage => PercentageScale::apply($this->commission_value, $amountMinor),
            CommissionType::Fixed => $this->commission_value,
        };
    }

    /** @param array<string, mixed> $context */
    private function evaluateCondition(string $field, mixed $requirement, array $context): bool
    {
        if (! array_key_exists($field, $context)) {
            return false;
        }

        $value = $context[$field];

        if (is_array($requirement)) {
            if (isset($requirement['in'])) {
                return is_array($requirement['in']) && in_array($value, $requirement['in'], true);
            }
            if (isset($requirement['not_in'])) {
                return is_array($requirement['not_in']) && ! in_array($value, $requirement['not_in'], true);
            }
            if (isset($requirement['min'])) {
                return is_numeric($value) && is_numeric($requirement['min']) && $value >= $requirement['min'];
            }
            if (isset($requirement['max'])) {
                return is_numeric($value) && is_numeric($requirement['max']) && $value <= $requirement['max'];
            }
            if (isset($requirement['equals'])) {
                return $value === $requirement['equals'];
            }
        }

        return $value === $requirement;
    }

    protected function getActivityLogName(): string
    {
        return 'affiliates';
    }
}
