<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\MerchantIdentity;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionLineSchedule;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionTemplateAdministration;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Commissions\Api\ProgramCommissionAdministration;
use AIArmada\Affiliates\Features\Commissions\Api\VolumeTierAdministration;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Commissions\Support\PercentageScale;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Identity\Actions\CreateAffiliate;
use AIArmada\Affiliates\Features\Identity\Actions\IssueActivityCredential;
use AIArmada\Affiliates\Features\Identity\Actions\RegisterAffiliate;
use AIArmada\Affiliates\Features\Identity\Actions\TouchActivityCredential;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateMetadataSelectionReader;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiaryReader;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Settings\AffiliateBonusSettings;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function d24Affiliate(string $code, array $attributes = []): Affiliate
{
    return Affiliate::create(array_merge([
        'code' => $code,
        'name' => 'D24 ' . $code,
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ], $attributes));
}

function d24Program(string $slug): AffiliateProgram
{
    return AffiliateProgram::create([
        'name' => 'D24 ' . $slug,
        'slug' => $slug . '-' . uniqid(),
        'status' => ProgramStatus::Active,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
}

function d24VerifiedAffiliate(?User $owner, string $code, string $email): Affiliate
{
    $create = function () use ($code, $email): Affiliate {
        $affiliate = d24Affiliate($code);
        $affiliate->addContactMethod(new ContactMethodData(
            type: 'email',
            purpose: 'general',
            value: $email,
            isPrimary: true,
            isVerified: true,
            verifiedAt: CarbonImmutable::now(),
        ));

        return $affiliate;
    };

    if ($owner !== null) {
        return OwnerContext::withOwner($owner, $create);
    }

    if (OwnerContext::isExplicitGlobal()) {
        return $create();
    }

    return OwnerContext::withOwner(null, $create);
}

function d24ExplicitGlobal(callable $callback): mixed
{
    return OwnerContext::withOwner(null, $callback);
}

function d24Owner(): User
{
    return User::query()->create([
        'name' => 'D24 Owner ' . Str::lower(Str::random(6)),
        'email' => 'd24-owner-' . Str::lower(Str::random(10)) . '@example.com',
        'password' => 'secret',
    ]);
}

test('merchant email lookup never falls back to another tenant affiliate', function (): void {
    config(['affiliates.owner.enabled' => true, 'affiliates.owner.include_global' => false, 'affiliates.owner.auto_assign_on_create' => true]);

    $ownerA = d24Owner();
    $ownerB = d24Owner();
    $email = 'cross-tenant-' . Str::lower(Str::random(8)) . '@example.com';
    $foreign = d24VerifiedAffiliate($ownerB, 'D24-FOREIGN-' . Str::upper(Str::random(6)), $email);

    expect(OwnerContext::withOwner($ownerA, fn (): ?string => app(MerchantIdentity::class)->findIdForEmail($email)))->toBeNull();

    config(['affiliates.owner.include_global' => true]);

    expect(OwnerContext::withOwner($ownerA, fn (): ?string => app(MerchantIdentity::class)->findIdForEmail($email)))->toBeNull()
        ->and($foreign->fresh()->id)->toBe($foreign->id);

    $globalEmail = 'global-' . Str::lower(Str::random(8)) . '@example.com';
    $global = d24ExplicitGlobal(fn (): Affiliate => d24VerifiedAffiliate(null, 'D24-GLOBAL-' . Str::upper(Str::random(6)), $globalEmail));

    expect(OwnerContext::withOwner($ownerA, fn (): ?string => app(MerchantIdentity::class)->findIdForEmail('  ' . mb_strtoupper($globalEmail) . '  ')))
        ->toBe((string) $global->getKey());
});

test('merchant email lookup normalizes incoming email addresses', function (): void {
    $email = 'normalized-' . Str::lower(Str::random(8)) . '@example.com';
    $affiliate = d24ExplicitGlobal(fn (): Affiliate => d24VerifiedAffiliate(null, 'D24-NORM-' . Str::upper(Str::random(6)), $email));

    expect(app(MerchantIdentity::class)->findIdForEmail('  ' . mb_strtoupper($email) . '  '))
        ->toBe((string) $affiliate->getKey())
        ->and(app(MerchantIdentity::class)->findIdForEmail('   '))->toBeNull();
});

test('non-commercial affiliates price as zero without consuming promotions', function (): void {
    $affiliate = d24Affiliate('D24-NONCOMMERCIAL-' . Str::upper(Str::random(6)), ['purpose' => 'internal_activity']);
    $promotion = AffiliateCommissionPromotion::create([
        'name' => 'Non commercial promo',
        'bonus_type' => 'flat',
        'bonus_value' => 500,
        'starts_at' => CarbonImmutable::now()->subDay(),
        'ends_at' => CarbonImmutable::now()->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);

    $result = app(CommissionRuleCalculation::class)->calculate((string) $affiliate->getKey(), 10000);

    expect($result->baseCommissionMinor)->toBe(0)
        ->and($result->volumeBonusMinor)->toBe(0)
        ->and($result->promotionBonusMinor)->toBe(0)
        ->and($result->finalCommissionMinor)->toBe(0)
        ->and($result->appliedRules)->toBe([])
        ->and($promotion->fresh()->current_uses)->toBe(0);
});

test('volume tier periods use their configured attainment windows', function (): void {
    $affiliate = d24Affiliate('D24-PERIOD-' . Str::upper(Str::random(6)));
    $occurredAt = CarbonImmutable::parse('2026-06-15 12:00:00');

    $tiers = app(VolumeTierAdministration::class);
    $tiers->create([
        'program_id' => null,
        'name' => 'Quarterly Tier',
        'period' => 'quarterly',
        'currency' => 'USD',
        'min_volume_minor' => 15000,
        'max_volume_minor' => null,
        'commission_rate_basis_points' => 1500,
    ]);

    AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'D24-PERIOD-Q-' . Str::upper(Str::random(6)),
        'value_minor' => 20000,
        'commission_minor' => 0,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::parse('2026-05-10 12:00:00'),
    ]);

    $result = app(CommissionRuleCalculation::class)->calculate((string) $affiliate->getKey(), 10000, occurredAt: $occurredAt);

    expect($result->volumeBonusMinor)->toBe(500)
        ->and($result->finalCommissionMinor)->toBe(1500);

    AffiliateVolumeTier::query()->delete();

    $tiers->create([
        'program_id' => null,
        'name' => 'Lifetime Tier',
        'period' => 'lifetime',
        'currency' => 'USD',
        'min_volume_minor' => 15000,
        'max_volume_minor' => null,
        'commission_rate_basis_points' => 1500,
    ]);

    $lifetime = app(CommissionRuleCalculation::class)->calculate((string) $affiliate->getKey(), 10000, occurredAt: $occurredAt);

    expect($lifetime->volumeBonusMinor)->toBe(500)
        ->and($lifetime->finalCommissionMinor)->toBe(1500);
});

test('frozen rate policy promotions ignore later live promotion mutations', function (): void {
    $program = d24Program('d24-frozen-promotion');
    $affiliate = d24Affiliate('D24-FROZEN-PROMO-' . Str::upper(Str::random(6)));
    $promotion = AffiliateCommissionPromotion::create([
        'program_id' => $program->id,
        'name' => 'Frozen bonus',
        'bonus_type' => 'flat',
        'bonus_value' => 250,
        'starts_at' => CarbonImmutable::now()->subDay(),
        'ends_at' => CarbonImmutable::now()->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subMinute());

    $promotion->delete();

    $result = app(CommissionRuleCalculation::class)->calculate(
        (string) $affiliate->getKey(),
        10000,
        ['program_id' => (string) $program->getKey()],
        CarbonImmutable::now(),
    );

    expect($result->promotionBonusMinor)->toBe(250)
        ->and($result->finalCommissionMinor)->toBe(1250)
        ->and($result->metadata['rate_policy_frozen'])->toBeTrue();
});

test('percentage scale config drives schedules rules promotions and tiers', function (): void {
    config(['affiliates.currency.percentage_scale' => 1000]);

    expect(PercentageScale::divisor())->toBe(100000);

    $schedule = new CommissionLineSchedule(
        defaultType: CommissionType::Percentage,
        defaultValue: 1000,
        tierRate: null,
        promotions: [],
        minimum: 0,
        maximum: null,
        lines: [[
            'key' => 'line',
            'basis_minor' => 100000,
            'type' => CommissionType::Percentage,
            'value' => 1000,
            'rule_id' => null,
        ]],
    );

    $rule = new AffiliateCommissionRule;
    $rule->forceFill(['commission_type' => CommissionType::Percentage, 'commission_value' => 1000]);

    $promotion = new AffiliateCommissionPromotion;
    $promotion->forceFill(['bonus_type' => 'percentage', 'bonus_value' => 1000]);

    $tier = new AffiliateVolumeTier;
    $tier->forceFill(['commission_rate_basis_points' => 1000]);

    expect($schedule->evaluate()['base'])->toBe(1000)
        ->and($rule->calculateCommission(100000))->toBe(1000)
        ->and($promotion->calculateBonus(100000))->toBe(1000)
        ->and($tier->getCommissionRatePercentage())->toBe(1.0);
});

test('conversion beneficiary lookup trims and matches affiliate codes case insensitively', function (): void {
    $affiliate = d24Affiliate('D24-CASE-' . Str::upper(Str::random(6)));
    $identity = spl_object_id($affiliate->getConnection());

    expect(app(ConversionBeneficiaryReader::class)->findByCode('  ' . mb_strtolower($affiliate->code) . '  ', $identity)?->reference->id)
        ->toBe((string) $affiliate->getKey())
        ->and(app(ConversionBeneficiaryReader::class)->findByCode('   ', $identity))->toBeNull();
});

test('registration and creation honor configured include global sponsor policy', function (): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => true,
        'affiliates.owner.auto_assign_on_create' => false,
        'affiliates.upline.enabled' => false,
    ]);

    $owner = d24Owner();
    $global = d24ExplicitGlobal(fn (): Affiliate => d24Affiliate('D24-GLOBAL-SPONSOR-' . Str::upper(Str::random(6))));

    $child = OwnerContext::withOwner($owner, fn (): Affiliate => app(CreateAffiliate::class)->handle([
        'name' => 'Global Sponsored Child',
        'parent_affiliate_id' => (string) $global->getKey(),
    ], $owner));

    expect($child->parent_affiliate_id)->toBe((string) $global->getKey());

    $registered = OwnerContext::withOwner($owner, fn () => app(RegisterAffiliate::class)->register(
        ['name' => 'Referred Child'],
        EloquentRecordReference::fromModel($owner),
        $global->code,
        null,
    ));

    expect(OwnerContext::withOwner($owner, fn (): mixed => Affiliate::query()->whereKey($registered->id)->value('parent_affiliate_id')))
        ->toBe((string) $global->getKey());

    config(['affiliates.owner.include_global' => false]);

    expect(fn () => OwnerContext::withOwner($owner, fn (): Affiliate => app(CreateAffiliate::class)->handle([
        'name' => 'Rejected Child',
        'parent_affiliate_id' => (string) $global->getKey(),
    ], $owner)))->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner($owner, fn () => app(RegisterAffiliate::class)->register(
            ['name' => 'Rejected Referred Child'],
            EloquentRecordReference::fromModel($owner),
            $global->code,
            null,
        )))->toThrow(InvalidArgumentException::class);
});

test('growth bonus calculation batches revenue queries instead of per affiliate lookups', function (): void {
    config(['affiliates.owner.enabled' => false]);
    Artisan::call('settings:clear-cache');
    AffiliateBonusSettings::fake([
        'growthEnabled' => true,
        'growthBonusAmount' => 7500,
        'growthMinGrowthPercent' => 50,
        'growthMinPreviousRevenue' => 1000,
        'growthMinPreviousRevenueCurrency' => 'USD',
    ]);

    $from = CarbonImmutable::now()->startOfMonth();
    $to = CarbonImmutable::now()->endOfMonth();
    $affiliates = [];

    for ($i = 0; $i < 8; $i++) {
        $affiliate = d24Affiliate('D24-GROW-' . $i . '-' . Str::upper(Str::random(4)));
        $affiliates[] = $affiliate;

        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'external_reference' => 'D24-GROW-PREV-' . $i . '-' . Str::upper(Str::random(4)),
            'value_minor' => 2000,
            'commission_minor' => 200,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => $from->subMonth()->addDay(),
        ]);
        AffiliateConversion::create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'external_reference' => 'D24-GROW-CUR-' . $i . '-' . Str::upper(Str::random(4)),
            'value_minor' => 4000,
            'commission_minor' => 400,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => $from->addDay(),
        ]);
    }

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $bonuses = app(PerformanceBonusCalculation::class)->calculatePerformanceBonuses(
        CommissionRuleType::Growth->value,
        $from,
        $to,
    );

    $queryCount = count($connection->getQueryLog());
    $connection->disableQueryLog();

    expect($bonuses)->toHaveCount(8)
        ->and($queryCount)->toBeLessThan(12);
});

test('order line pricing loads commission rules once per calculation', function (): void {
    $affiliate = d24Affiliate('D24-LINES-' . Str::upper(Str::random(6)));
    AffiliateCommissionRule::create([
        'name' => 'D24 line rule',
        'rule_type' => 'product',
        'priority' => 1,
        'conditions' => ['sku' => ['in' => ['D24-SKU']]],
        'commission_type' => 'percentage',
        'commission_value' => 1500,
        'is_active' => true,
    ]);

    $lines = [];

    for ($i = 0; $i < 5; $i++) {
        $lines[] = [
            'key' => 'line-' . $i,
            'sku' => 'D24-SKU',
            'quantity' => 1,
            'unit_price_minor' => 10000,
            'discount_minor' => 0,
            'tax_minor' => 0,
        ];
    }

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $result = app(CommissionRuleCalculation::class)->calculateForOrderLines((string) $affiliate->getKey(), $lines, 0, 0);

    $ruleQueries = collect($connection->getQueryLog())
        ->filter(static fn (array $query): bool => str_contains($query['query'], 'affiliate_commission_rules'))
        ->count();
    $connection->disableQueryLog();

    expect($result->finalTotalMinor)->toBe(7500)
        ->and($ruleQueries)->toBe(1);
});

test('metadata reporting loads verified contact emails without per affiliate queries', function (): void {
    $selection = ['d24_batch' => Str::lower(Str::random(10))];
    $ids = [];
    $emails = [];

    d24ExplicitGlobal(function () use ($selection, &$ids, &$emails): void {
        for ($i = 0; $i < 8; $i++) {
            $email = 'd24-report-' . $i . '-' . Str::lower(Str::random(6)) . '@example.com';
            $affiliate = d24VerifiedAffiliate(null, 'D24-REPORT-' . $i . '-' . Str::upper(Str::random(4)), $email);
            $affiliate->forceFill(['metadata' => $selection])->save();
            $ids[] = (string) $affiliate->getKey();
            $emails[(string) $affiliate->getKey()] = $email;
        }
    });

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $profiles = d24ExplicitGlobal(fn (): array => app(AffiliateMetadataSelectionReader::class)
        ->globalReportingIdentities($ids, [$selection]));

    $contactQueries = collect($connection->getQueryLog())
        ->filter(static fn (array $query): bool => str_contains($query['query'], 'contact_methods'))
        ->count();
    $connection->disableQueryLog();

    expect($profiles)->toHaveCount(8)
        ->and($contactQueries)->toBe(1);

    foreach ($ids as $id) {
        expect($profiles[$id]->contactEmail)->toBe($emails[$id]);
    }
});

test('applying tiered and MLM templates persists tiers and overrides on programs', function (): void {
    $program = d24Program('d24-template-target');
    $administration = app(CommissionTemplateAdministration::class);

    $tieredId = $administration->createTieredVolume('D24 Tiered', 500, [
        ['min_volume' => 0, 'max_volume' => 1000, 'bonus_rate' => 0],
        ['min_volume' => 1001, 'max_volume' => null, 'bonus_rate' => 100],
    ]);
    $administration->applyToProgram($tieredId, (string) $program->getKey());

    $tiers = AffiliateVolumeTier::query()->where('program_id', $program->id)->orderBy('min_volume_minor')->get();

    expect($program->fresh()->default_commission_rate_basis_points)->toBe(500)
        ->and($tiers)->toHaveCount(2)
        ->and((int) $tiers[0]->min_volume_minor)->toBe(0)
        ->and((int) $tiers[0]->commission_rate_basis_points)->toBe(500)
        ->and((int) $tiers[1]->min_volume_minor)->toBe(1001)
        ->and((int) $tiers[1]->commission_rate_basis_points)->toBe(600)
        ->and($tiers[0]->currency)->toBe('USD');

    $mlmId = $administration->createMlm('D24 MLM', 1000, [50, 25, 10]);
    $administration->applyToProgram($mlmId, (string) $program->getKey());

    expect($program->fresh()->metadata['mlm_overrides'] ?? null)->toBe([1 => 50, 2 => 25, 3 => 10]);

    $affiliate = d24Affiliate('D24-TEMPLATE-AFF-' . Str::upper(Str::random(6)));

    expect(fn () => $administration->applyToAffiliate($mlmId, (string) $affiliate->getKey()))
        ->toThrow(InvalidArgumentException::class);
});

test('commission template create and update validate rule payloads', function (): void {
    $administration = app(CommissionTemplateAdministration::class);

    expect(fn () => $administration->create(['name' => 'Invalid Rules', 'rules' => 'not-an-array']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $administration->create([
            'name' => 'Invalid Rule Shape',
            'rules' => ['commission_rules' => [['type' => 'affiliate', 'commission_type' => 'percentage', 'rate' => 'free']]],
        ]))->toThrow(ValidationException::class)
        ->and(fn () => $administration->create([
            'name' => 'Invalid Tier Shape',
            'rules' => ['volume_tiers' => [['min_volume' => 'many', 'bonus_rate' => 0]]],
        ]))->toThrow(ValidationException::class);

    $id = $administration->createStandardPercentage('D24 Valid', 1000);

    expect(fn () => $administration->update($id, ['rules' => ['commission_rules' => [['type' => 'affiliate', 'commission_type' => 'percentage', 'rate' => -1]]]]))
        ->toThrow(ValidationException::class)
        ->and(AffiliateCommissionTemplate::query()->findOrFail($id))->not->toBeNull();
});

test('line component calculation does not consume promotions without lines', function (): void {
    $affiliate = d24Affiliate('D24-ZERO-LINES-' . Str::upper(Str::random(6)));
    $promotion = AffiliateCommissionPromotion::create([
        'name' => 'Empty order promotion',
        'bonus_type' => 'flat',
        'bonus_value' => 500,
        'starts_at' => CarbonImmutable::now()->subDay(),
        'ends_at' => CarbonImmutable::now()->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);

    $result = app(CommissionRuleCalculation::class)->calculateLineComponents((string) $affiliate->getKey(), []);

    expect($result->lines)->toBe([])
        ->and($result->promotionTotalMinor)->toBe(0)
        ->and($result->finalTotalMinor)->toBe(0)
        ->and($result->appliedRules)->toBe([])
        ->and($promotion->fresh()->current_uses)->toBe(0);
});

test('promotion affiliate id locks are capped and batched', function (): void {
    $program = d24Program('d24-promotion-ids');
    $affiliates = [];
    for ($i = 0; $i < 3; $i++) {
        $affiliates[] = d24Affiliate('D24-PROMO-AFF-' . $i . '-' . Str::upper(Str::random(4)));
    }
    $ids = array_map(static fn (Affiliate $affiliate): string => (string) $affiliate->getKey(), $affiliates);

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $promotionId = app(ProgramCommissionAdministration::class)->createPromotion(
        (string) $program->getKey(),
        [
            'name' => 'Batched promotion',
            'bonus_type' => 'flat',
            'bonus_value' => 100,
            'starts_at' => CarbonImmutable::now()->subDay(),
            'ends_at' => CarbonImmutable::now()->addDay(),
            'affiliate_ids' => [$ids[2], $ids[0], $ids[0], $ids[1]],
        ],
    );

    $lockQueries = collect($connection->getQueryLog())
        ->filter(static fn (array $query): bool => str_contains($query['query'], 'affiliate_affiliates') && str_contains(mb_strtolower($query['query']), 'for update'))
        ->count();
    $connection->disableQueryLog();

    $promotion = AffiliateCommissionPromotion::query()->findOrFail($promotionId);

    expect($lockQueries)->toBe(1)
        ->and($promotion->affiliate_ids)->toBe([$ids[0], $ids[1], $ids[2]]);

    $tooMany = Validator::make(
        ['affiliate_ids' => array_map(static fn (): string => (string) Str::uuid(), range(1, 501))],
        ['affiliate_ids' => ['nullable', 'array', 'max:500']],
    );

    expect($tooMany->fails())->toBeTrue()
        ->and(fn () => app(ProgramCommissionAdministration::class)->createPromotion(
            (string) $program->getKey(),
            [
                'name' => 'Too many affiliates',
                'bonus_type' => 'flat',
                'bonus_value' => 100,
                'starts_at' => CarbonImmutable::now()->subDay(),
                'ends_at' => CarbonImmutable::now()->addDay(),
                'affiliate_ids' => array_map(static fn (): string => (string) Str::uuid(), range(1, 501)),
            ],
        ))->toThrow(ValidationException::class);
});

test('activity credential touch allows global identities when owner mode is disabled with an ambient owner', function (): void {
    config(['affiliates.owner.enabled' => false]);

    $affiliate = d24ExplicitGlobal(fn (): Affiliate => d24Affiliate('D24-TOUCH-' . Str::upper(Str::random(6)), [
        'owner_type' => null,
        'owner_id' => null,
    ]));
    $issued = app(IssueActivityCredential::class)->handle($affiliate);
    $owner = d24Owner();

    $touched = OwnerContext::withOwner($owner, fn (): bool => app(TouchActivityCredential::class)->handle(
        (string) $affiliate->getKey(),
        $issued['plaintext_secret'],
    ));

    expect($touched)->toBeTrue()
        ->and(AffiliateCredential::query()->findOrFail($issued['credential']->id)->last_used_at)->not->toBeNull();
});
