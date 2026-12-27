<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Actions;

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionTemplateAdministration;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final readonly class AdministerCommissionTemplates implements CommissionTemplateAdministration
{
    public function __construct(
        private AffiliateAdministration $affiliates,
        private ProgramAdministration $programs,
    ) {}

    public function create(array $attributes): string
    {
        $validated = $this->validatedAttributes($attributes, true);

        return (new AffiliateCommissionTemplate)->getConnection()->transaction(function () use ($validated): string {
            $template = new AffiliateCommissionTemplate($validated);
            if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                $owner = OwnerContext::resolveConfigured(AffiliateCommissionTemplate::ownerScopeConfig());
                OwnerContext::assertResolvedOrExplicitGlobal($owner, 'Template creation requires an owner context or explicit global context.');
                if ($owner !== null) {
                    $template->owner()->associate($owner);
                }
            }

            $this->persist($template);

            return (string) $template->getKey();
        }, attempts: 3);
    }

    public function update(string $templateId, array $attributes): void
    {
        $validated = $this->validatedAttributes($attributes, false);

        (new AffiliateCommissionTemplate)->getConnection()->transaction(function () use ($templateId, $validated): void {
            $template = $this->lockTemplate($templateId);
            $template->fill($validated);
            $this->persist($template);
        }, attempts: 3);
    }

    public function delete(string $templateId): bool
    {
        return (new AffiliateCommissionTemplate)->getConnection()->transaction(function () use ($templateId): bool {
            return (bool) $this->lockTemplate($templateId)->delete();
        }, attempts: 3);
    }

    /**
     * Create a standard percentage template.
     */
    public function createStandardPercentage(
        string $name,
        int $rateBasisPoints = 1000,
        bool $isDefault = false
    ): string {
        $percentageRate = $rateBasisPoints / 100;

        return $this->create([
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => "Standard {$percentageRate}% commission on all sales",
            'is_default' => $isDefault,
            'is_active' => true,
            'rules' => [
                'commission_rules' => [
                    [
                        'type' => CommissionRuleType::Affiliate->value,
                        'commission_type' => CommissionType::Percentage->value,
                        'rate' => $rateBasisPoints,
                        'conditions' => [],
                    ],
                ],
                'volume_tiers' => [],
                'mlm_overrides' => [],
            ],
        ]);
    }

    /**
     * Create a tiered volume template.
     */
    public function createTieredVolume(
        string $name,
        int $baseRateBasisPoints = 500,
        array $volumeTiers = []
    ): string {
        $defaultTiers = empty($volumeTiers) ? [
            ['min_volume' => 0, 'max_volume' => 100000, 'bonus_rate' => 0],
            ['min_volume' => 100001, 'max_volume' => 500000, 'bonus_rate' => 100],
            ['min_volume' => 500001, 'max_volume' => 1000000, 'bonus_rate' => 200],
            ['min_volume' => 1000001, 'max_volume' => null, 'bonus_rate' => 300],
        ] : $volumeTiers;

        return $this->create([
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => 'Volume-based tiered commission with bonuses',
            'is_default' => false,
            'is_active' => true,
            'rules' => [
                'commission_rules' => [
                    [
                        'type' => CommissionRuleType::Affiliate->value,
                        'commission_type' => CommissionType::Percentage->value,
                        'rate' => $baseRateBasisPoints,
                        'conditions' => [],
                    ],
                ],
                'volume_tiers' => $defaultTiers,
                'mlm_overrides' => [],
            ],
        ]);
    }

    /**
     * Create an MLM template with override commissions.
     */
    public function createMlm(
        string $name,
        int $baseRateBasisPoints = 1000,
        array $overridePercentages = [50, 25, 10]
    ): string {
        $overrides = [];
        foreach ($overridePercentages as $level => $percentage) {
            $overrides[$level + 1] = $percentage;
        }

        return $this->create([
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => 'MLM structure with ' . count($overridePercentages) . '-level overrides',
            'is_default' => false,
            'is_active' => true,
            'rules' => [
                'commission_rules' => [
                    [
                        'type' => CommissionRuleType::Affiliate->value,
                        'commission_type' => CommissionType::Percentage->value,
                        'rate' => $baseRateBasisPoints,
                        'conditions' => [],
                    ],
                ],
                'volume_tiers' => [],
                'mlm_overrides' => $overrides,
            ],
        ]);
    }

    public function applyToAffiliate(string $templateId, string $affiliateId): void
    {
        $template = AffiliateCommissionTemplate::query()->active()->findOrFail($templateId);
        $this->assertTargetSupportsTemplate($template, 'affiliates');
        $rule = collect($template->getCommissionRules())->firstWhere('type', CommissionRuleType::Affiliate->value);
        if ($rule !== null) {
            $this->affiliates->update($affiliateId, [
                'commission_type' => $rule['commission_type'],
                'commission_rate' => $rule['rate'],
            ]);
        }
    }

    public function applyToProgram(string $templateId, string $programId): void
    {
        $template = AffiliateCommissionTemplate::query()->active()->findOrFail($templateId);
        $rules = collect($template->getCommissionRules());
        $rule = $rules->firstWhere('type', CommissionRuleType::Program->value) ?? $rules->first();
        $tiers = $template->getVolumeTiers();
        $overrides = $template->getMlmOverrides();
        $baseRate = is_array($rule) ? (int) $rule['rate'] : 0;

        (new AffiliateProgram)->getConnection()->transaction(function () use ($template, $programId, $rule, $tiers, $overrides, $baseRate): void {
            $program = AffiliateProgram::query()->findOrFail($programId);
            $existingMetadata = is_array($program->metadata) ? $program->metadata : [];
            $metadata = $existingMetadata;

            if ($overrides !== []) {
                $metadata['mlm_overrides'] = $overrides;
            } elseif (array_key_exists('mlm_overrides', $template->rules) && array_key_exists('mlm_overrides', $metadata)) {
                unset($metadata['mlm_overrides']);
            }

            $update = [];

            if ($rule !== null) {
                $update['commission_type'] = $rule['commission_type'];
                $update['default_commission_rate_basis_points'] = $rule['rate'];
            }

            if ($metadata !== $existingMetadata) {
                $update['metadata'] = $metadata;
            }

            if ($update !== []) {
                $this->programs->update($programId, $update);
            }

            $this->syncVolumeTiers($programId, $template, $tiers, $baseRate, $program->getAttribute('currency'));
        });
    }

    private function lockTemplate(string $templateId): AffiliateCommissionTemplate
    {
        if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
            OwnerWriteGuard::findOrFailForOwner(AffiliateCommissionTemplate::class, $templateId);
        }

        return AffiliateCommissionTemplate::query()->lockForUpdate()->findOrFail($templateId);
    }

    private function persist(AffiliateCommissionTemplate $template): void
    {
        if ($template->is_default) {
            $query = AffiliateCommissionTemplate::query()->where('is_default', true);
            if ($template->exists) {
                $query->whereKeyNot($template->getKey());
            }
            if (OwnerScopeConfigFactory::fromConfig('affiliates.owner')->enabled) {
                $query->where('owner_type', $template->owner_type)->where('owner_id', $template->owner_id);
            }
            $query->update(['is_default' => false, 'default_owner_key' => null]);
        }

        $template->forceFill([
            'default_owner_key' => $template->is_default
                ? hash('sha256', json_encode([$template->owner_type, $template->owner_id], JSON_THROW_ON_ERROR))
                : null,
        ]);
        $template->save();
    }

    private function assertTargetSupportsTemplate(AffiliateCommissionTemplate $template, string $target): void
    {
        if ($template->getVolumeTiers() === [] && $template->getMlmOverrides() === []) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Commission template volume tiers and MLM overrides cannot be applied to %s.',
            $target,
        ));
    }

    /** @param array<int, array<string, mixed>> $tiers */
    private function syncVolumeTiers(string $programId, AffiliateCommissionTemplate $template, array $tiers, int $baseRate, mixed $currency): void
    {
        AffiliateVolumeTier::query()
            ->where('program_id', $programId)
            ->get()
            ->each(static function (AffiliateVolumeTier $tier): void {
                $tier->delete();
            });

        if ($tiers === []) {
            return;
        }

        $currencyCode = is_string($currency) && mb_trim($currency) !== ''
            ? mb_strtoupper(mb_trim($currency))
            : mb_strtoupper((string) config('affiliates.currency.default', 'MYR'));

        foreach (array_values($tiers) as $index => $tier) {
            AffiliateVolumeTier::query()->create([
                'program_id' => $programId,
                'name' => is_string($tier['name'] ?? null) && mb_trim($tier['name']) !== ''
                    ? mb_trim($tier['name'])
                    : $template->name . ' Tier ' . ($index + 1),
                'min_volume_minor' => (int) $tier['min_volume'],
                'max_volume_minor' => isset($tier['max_volume']) ? (int) $tier['max_volume'] : null,
                'commission_rate_basis_points' => $baseRate + (int) $tier['bonus_rate'],
                'currency' => $currencyCode,
                'period' => is_string($tier['period'] ?? null) && in_array($tier['period'], ['weekly', 'monthly', 'quarterly', 'yearly', 'lifetime'], true)
                    ? $tier['period']
                    : 'monthly',
            ]);
        }
    }

    /** @param array<string, mixed> $attributes
     * @return array<string, mixed>
     */
    private function validatedAttributes(array $attributes, bool $creating): array
    {
        $attributes = Arr::only($attributes, ['name', 'slug', 'description', 'is_default', 'is_active', 'rules', 'metadata']);

        $rules = [
            'name' => $creating ? ['required', 'string', 'max:255'] : ['sometimes', 'required', 'string', 'max:255'],
            'slug' => $creating ? ['nullable', 'string', 'max:255'] : ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'rules' => $creating ? ['present', 'array'] : ['sometimes', 'array'],
            'rules.commission_rules' => ['sometimes', 'array'],
            'rules.commission_rules.*' => ['array'],
            'rules.commission_rules.*.type' => ['required', 'string', Rule::in(array_map(static fn (CommissionRuleType $type): string => $type->value, CommissionRuleType::cases()))],
            'rules.commission_rules.*.commission_type' => ['required', Rule::enum(CommissionType::class)],
            'rules.commission_rules.*.rate' => ['required', 'integer', 'min:0'],
            'rules.commission_rules.*.conditions' => ['sometimes', 'nullable', 'array'],
            'rules.volume_tiers' => ['sometimes', 'array'],
            'rules.volume_tiers.*' => ['array'],
            'rules.volume_tiers.*.min_volume' => ['required', 'integer', 'min:0'],
            'rules.volume_tiers.*.max_volume' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'rules.volume_tiers.*.bonus_rate' => ['required', 'integer', 'min:0'],
            'rules.mlm_overrides' => ['sometimes', 'array'],
            'rules.mlm_overrides.*' => ['required', 'numeric', 'min:0', 'max:100'],
            'metadata' => ['nullable', 'array'],
        ];

        $validated = Validator::make($attributes, $rules)->validate();

        foreach (['rules', 'metadata'] as $field) {
            if (array_key_exists($field, $attributes) && ! array_key_exists($field, $validated)) {
                $validated[$field] = $attributes[$field];
            }
        }

        return $validated;
    }
}
