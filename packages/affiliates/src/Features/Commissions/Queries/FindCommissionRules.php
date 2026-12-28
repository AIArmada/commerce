<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Queries;

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRulePreview;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleQuote;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class FindCommissionRules implements CommissionRulePreview
{
    public function __construct(private readonly ProgramReferenceReader $programs) {}

    /**
     * @param  array<string, mixed>  $context
     * @return Collection<int, AffiliateCommissionRule>
     */
    public function matchingRules(array $context, CarbonImmutable $occurredAt): Collection
    {
        return $this->rulesForProgram($context['program_id'] ?? null, $occurredAt)
            ->filter(static fn (AffiliateCommissionRule $rule): bool => $rule->matches($context, $occurredAt));
    }

    /** @return Collection<int, AffiliateCommissionRule> */
    public function rulesForProgram(mixed $programId, ?CarbonImmutable $occurredAt = null): Collection
    {
        return $this->activeForProgram($programId, $occurredAt);
    }

    public function previewCatalogRules(string $programId, array $contexts): array
    {
        $this->programs->assertReadable($programId);

        $rules = $this->activeForProgram($programId)->filter(
            static fn (AffiliateCommissionRule $rule): bool => in_array($rule->rule_type, [
                CommissionRuleType::Product,
                CommissionRuleType::Category,
                CommissionRuleType::Program,
            ], true),
        );

        $quotes = [];

        foreach ($contexts as $context) {
            $context['program_id'] = $programId;
            $winner = $rules->first(static fn (AffiliateCommissionRule $rule): bool => $rule->matches($context));
            $quotes[] = $winner === null ? null : new CommissionRuleQuote(
                (string) $winner->getKey(),
                $winner->commission_type->value,
                $winner->commission_value,
            );
        }

        return $quotes;
    }

    /** @return Collection<int, AffiliateCommissionRule> */
    private function activeForProgram(mixed $programId, ?CarbonImmutable $occurredAt = null): Collection
    {
        return AffiliateCommissionRule::query()
            ->active($occurredAt)
            ->ordered()
            ->orderBy('id')
            ->when(
                $programId,
                fn (Builder $query) => $query->where(function (Builder $inner) use ($programId): void {
                    $inner->whereNull('program_id')->orWhere('program_id', $programId);
                }),
                fn (Builder $query) => $query->whereNull('program_id')
            )
            ->get()
            ->filter(static fn (AffiliateCommissionRule $rule): bool => ! $rule->rule_type->isPerformanceBonus());
    }
}
