<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Actions;

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\ProgramCommissionAdministration;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Support\PercentageScale;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAccessGuard;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final readonly class AdministerProgramCommissions implements ProgramCommissionAdministration
{
    private const int MAX_AFFILIATE_IDS = 500;

    private const int AFFILIATE_LOCK_CHUNK = 500;

    public function __construct(private ProgramReferenceReader $programs) {}

    public function createRule(string $programId, array $data): string
    {
        return (new AffiliateCommissionRule)->getConnection()->transaction(function () use ($programId, $data): string {
            $this->lockProgram($programId);

            return (string) AffiliateCommissionRule::query()->create([
                ...$this->ruleAttributes($data),
                'program_id' => $programId,
            ])->getKey();
        }, attempts: 3);
    }

    public function updateRule(string $programId, string $ruleId, array $data): void
    {
        (new AffiliateCommissionRule)->getConnection()->transaction(function () use ($programId, $ruleId, $data): void {
            $this->lockProgram($programId);
            $rule = AffiliateCommissionRule::query()->where('program_id', $programId)->lockForUpdate()->findOrFail($ruleId);
            $rule->update($this->ruleAttributes(array_replace($rule->only([
                'name', 'rule_type', 'priority', 'conditions', 'commission_type', 'commission_value',
                'starts_at', 'ends_at', 'is_active', 'metadata',
            ]), $data)));
        }, attempts: 3);
    }

    public function deleteRule(string $programId, string $ruleId): bool
    {
        return (new AffiliateCommissionRule)->getConnection()->transaction(function () use ($programId, $ruleId): bool {
            $this->lockProgram($programId);

            return (bool) AffiliateCommissionRule::query()->where('program_id', $programId)->lockForUpdate()->findOrFail($ruleId)->delete();
        }, attempts: 3);
    }

    public function createPromotion(string $programId, array $data): string
    {
        return (new AffiliateCommissionRule)->getConnection()->transaction(function () use ($programId, $data): string {
            $this->lockProgram($programId);

            return (string) AffiliateCommissionPromotion::query()->create([
                ...$this->promotionAttributes($data),
                'program_id' => $programId,
                'current_uses' => 0,
            ])->getKey();
        }, attempts: 3);
    }

    public function updatePromotion(string $programId, string $promotionId, array $data): void
    {
        (new AffiliateCommissionRule)->getConnection()->transaction(function () use ($programId, $promotionId, $data): void {
            $this->lockProgram($programId);
            $promotion = AffiliateCommissionPromotion::query()->where('program_id', $programId)->lockForUpdate()->findOrFail($promotionId);
            $promotion->update($this->promotionAttributes(array_replace($promotion->only([
                'name', 'description', 'bonus_type', 'bonus_value', 'conditions',
                'starts_at', 'ends_at', 'max_uses', 'affiliate_ids',
            ]), $data)));
        }, attempts: 3);
    }

    public function deletePromotion(string $programId, string $promotionId): bool
    {
        return (new AffiliateCommissionRule)->getConnection()->transaction(function () use ($programId, $promotionId): bool {
            $this->lockProgram($programId);

            return (bool) AffiliateCommissionPromotion::query()->where('program_id', $programId)->lockForUpdate()->findOrFail($promotionId)->delete();
        }, attempts: 3);
    }

    private function lockProgram(string $programId): void
    {
        $connection = (new AffiliateCommissionRule)->getConnection();

        app(AffiliateAccessGuard::class)->assertConnection(spl_object_id($connection));

        foreach ([new AffiliateCommissionRule, new AffiliateCommissionPromotion] as $model) {
            if ($model->getConnection() !== $connection) {
                throw new RuntimeException('Program commission administration requires a shared database connection.');
            }
        }

        $this->programs->lockForAdministration($programId, spl_object_id($connection));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ruleAttributes(array $data): array
    {
        $data['rule_type'] = ($data['rule_type'] ?? null) instanceof CommissionRuleType ? $data['rule_type']->value : ($data['rule_type'] ?? null);
        $data['commission_type'] = ($data['commission_type'] ?? null) instanceof CommissionType ? $data['commission_type']->value : ($data['commission_type'] ?? null);

        $attributes = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'rule_type' => ['required', Rule::in(array_map(static fn (CommissionRuleType $type): string => $type->value, CommissionRuleType::programRuleCases()))],
            'priority' => ['required', 'integer'],
            'conditions' => ['nullable', 'array'],
            'commission_type' => ['required', Rule::enum(CommissionType::class)],
            'commission_value' => ['required', 'integer', 'min:0'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', ...(! empty($data['starts_at']) ? ['after_or_equal:starts_at'] : [])],
            'is_active' => ['sometimes', 'boolean'],
            'metadata' => ['nullable', 'array'],
        ])->validate();

        $attributes['conditions'] ??= [];

        if ($attributes['commission_type'] === CommissionType::Percentage->value && (int) $attributes['commission_value'] > PercentageScale::maxRate()) {
            throw ValidationException::withMessages(['commission_value' => sprintf('Percentage commission must not exceed %d basis points.', PercentageScale::maxRate())]);
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function promotionAttributes(array $data): array
    {
        $attributes = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'bonus_type' => ['required', 'in:percentage,flat,multiplier'],
            'bonus_value' => ['required', 'integer', 'min:0'],
            'conditions' => ['nullable', 'array'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after_or_equal:starts_at'],
            'max_uses' => ['nullable', 'integer', 'min:0'],
            'affiliate_ids' => ['nullable', 'array', 'max:' . self::MAX_AFFILIATE_IDS],
            'affiliate_ids.*' => ['required', 'uuid'],
        ])->validate();

        $ids = array_values(array_unique($attributes['affiliate_ids'] ?? []));
        sort($ids, SORT_STRING);
        $connectionIdentity = spl_object_id((new AffiliateCommissionPromotion)->getConnection());
        app(AffiliateAccessGuard::class)->assertConnection($connectionIdentity);

        foreach (array_chunk($ids, self::AFFILIATE_LOCK_CHUNK) as $chunk) {
            $locked = Affiliate::query()
                ->forOwner(includeGlobal: false)
                ->whereIn('id', $chunk)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            if (count($locked) !== count($chunk) || array_diff($chunk, $locked) !== []) {
                throw ValidationException::withMessages(['affiliate_ids' => 'One or more affiliates are not accessible in the current owner scope.']);
            }
        }

        $attributes['affiliate_ids'] = $ids === [] ? null : $ids;

        return $attributes;
    }
}
