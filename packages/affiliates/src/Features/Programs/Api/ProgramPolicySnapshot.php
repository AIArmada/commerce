<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Api;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use Carbon\CarbonImmutable;

final readonly class ProgramPolicySnapshot
{
    /** @param array<string, mixed> $termsSnapshot */
    public function __construct(
        public string $id,
        public string $programId,
        public int $versionNumber,
        public CommissionType $commissionType,
        public int $commissionValue,
        public ?int $cookieLifetimeDays,
        public ?int $maturityDays,
        public ?string $qualificationEvent,
        public array $termsSnapshot,
        public ?CarbonImmutable $effectiveFrom,
        public ?CarbonImmutable $effectiveUntil,
        public ?CarbonImmutable $publishedAt,
    ) {}

    public static function fromModel(AffiliateProgramPolicyVersion $version): self
    {
        return new self(
            id: (string) $version->getKey(),
            programId: (string) $version->program_id,
            versionNumber: (int) $version->version_number,
            commissionType: $version->commission_type,
            commissionValue: (int) $version->commission_value,
            cookieLifetimeDays: $version->cookie_lifetime_days,
            maturityDays: $version->maturity_days,
            qualificationEvent: $version->qualification_event,
            termsSnapshot: $version->terms_snapshot ?? [],
            effectiveFrom: $version->effective_from,
            effectiveUntil: $version->effective_until,
            publishedAt: $version->published_at,
        );
    }

    public function requiresAcceptance(): bool
    {
        return (bool) ($this->termsSnapshot['require_acceptance'] ?? false);
    }

    /** @return array<string, mixed> */
    public function linePricingOptions(): array
    {
        $linePricing = $this->termsSnapshot['line_pricing'] ?? null;

        return is_array($linePricing) ? $linePricing : [];
    }

    /** @return array<string, mixed> */
    public function budgetTerms(): array
    {
        $budgets = $this->termsSnapshot['budgets'] ?? null;

        return is_array($budgets) ? $budgets : [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'program_id' => $this->programId,
            'version_number' => $this->versionNumber,
            'commission_type' => $this->commissionType->value,
            'commission_value' => $this->commissionValue,
            'cookie_lifetime_days' => $this->cookieLifetimeDays,
            'maturity_days' => $this->maturityDays,
            'qualification_event' => $this->qualificationEvent,
            'terms_snapshot' => $this->termsSnapshot,
            'effective_from' => $this->effectiveFrom?->toIso8601String(),
            'effective_until' => $this->effectiveUntil?->toIso8601String(),
            'published_at' => $this->publishedAt?->toIso8601String(),
        ];
    }
}
