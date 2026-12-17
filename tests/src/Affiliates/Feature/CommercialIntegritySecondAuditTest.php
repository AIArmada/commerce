<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionQualification;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBudgetCommitment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function secondAuditAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Second Audit {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function secondAuditProgram(string $slug, array $terms): array
{
    $program = AffiliateProgram::create([
        'name' => 'Second Audit ' . $slug,
        'slug' => $slug,
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), array_merge([
        'commission_type' => 'percentage',
        'commission_value' => 1000,
    ], $terms));
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    return [$program, $versionId];
}

function secondAuditRecord(Affiliate $affiliate, AffiliateProgram $program, string $reference): AffiliateConversion
{
    AffiliateProgramMembership::query()->createOrFirst([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
    ], [
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(2),
        'approved_at' => CarbonImmutable::now()->subDay(),
    ]);

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    return AffiliateConversion::query()->findOrFail($data->id);
}

function bindSecondAuditSource(array $rows): void
{
    app()->instance(AuthoritativeConversionSource::class, new class($rows) implements AuthoritativeConversionSource
    {
        /** @param list<array<string, mixed>> $rows */
        public function __construct(private readonly array $rows) {}

        public function expectedSales(): iterable
        {
            return $this->rows;
        }
    });
}

test('auto approval is blocked when the accepted policy requires a qualification event', function (): void {
    config(['affiliates.commissions.auto_approve' => true]);

    [$program, $versionId] = secondAuditProgram('second-audit-event', [
        'qualification_event' => 'delivered',
        'maturity_days' => 0,
    ]);
    $affiliate = secondAuditAffiliate('SEC001');

    $conversion = secondAuditRecord($affiliate, $program, 'SEC-EVT-1');

    expect($conversion->program_policy_version_id)->toBe($versionId)
        ->and($conversion->status->equals(ApprovedConversion::class))->toBeFalse()
        ->and($conversion->mature_at)->toBeNull();

    $qualification = app(ConversionQualification::class);

    expect($qualification->recordQualificationEvent((string) $conversion->getKey(), 'delivered', CarbonImmutable::now()))
        ->toBeTrue()
        ->and($conversion->fresh()->mature_at)->not->toBeNull();
});

test('manual approval enforces the accepted policy gate including holds and missing policies', function (): void {
    [$program, $versionId] = secondAuditProgram('second-audit-manual', [
        'qualification_event' => 'delivered',
        'maturity_days' => 0,
    ]);
    $affiliate = secondAuditAffiliate('SEC002');
    $conversion = secondAuditRecord($affiliate, $program, 'SEC-MAN-1');

    $administration = app(ConversionAdministration::class);

    expect(fn () => $administration->transition((string) $conversion->getKey(), 'approved'))
        ->toThrow(LogicException::class);

    app(ConversionQualification::class)->recordQualificationEvent(
        (string) $conversion->getKey(),
        'delivered',
    );

    expect($administration->transition((string) $conversion->getKey(), 'approved'))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();

    $orphan = AffiliateConversion::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'program_policy_version_id' => (string) Str::uuid(),
        'external_reference' => 'SEC-MAN-2',
        'conversion_type' => 'purchase',
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => CarbonImmutable::now()->subDay(),
    ]);

    expect(fn () => $administration->transition((string) $orphan->getKey(), 'approved'))
        ->toThrow(LogicException::class);
});

test('persisted maturity from the accepted version survives later policy changes', function (): void {
    [$program] = secondAuditProgram('second-audit-history', [
        'maturity_days' => 30,
    ]);
    $affiliate = secondAuditAffiliate('SEC003');
    $conversion = secondAuditRecord($affiliate, $program, 'SEC-HIST-1');

    secondAuditProgramActivateZeroMaturity($program);

    $administration = app(ConversionAdministration::class);

    expect($conversion->fresh()->mature_at?->gt(CarbonImmutable::now()))->toBeTrue()
        ->and(fn () => $administration->transition((string) $conversion->getKey(), 'approved'))
        ->toThrow(LogicException::class);
});

function secondAuditProgramActivateZeroMaturity(AffiliateProgram $program): void
{
    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'maturity_days' => 0,
    ]);
    $admin->activate($versionId, CarbonImmutable::now());
}

test('count ceilings exhaust without partial commitment and rejection releases the count', function (): void {
    [$program] = secondAuditProgram('second-audit-count', [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_count' => 1,
        ],
    ]);
    $affiliate = secondAuditAffiliate('SEC004');

    $first = secondAuditRecord($affiliate, $program, 'SEC-CNT-1');

    expect($first->budget_committed_minor)->toBe(1000);

    $second = secondAuditRecord($affiliate, $program, 'SEC-CNT-2');

    expect($second->commission_minor)->toBe(1000)
        ->and($second->budget_committed_minor)->toBe(0)
        ->and($second->metadata['budget_exhausted'] ?? false)->toBeTrue();

    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->firstOrFail();

    expect($commitment->committed_count)->toBe(1)
        ->and($commitment->count_ceiling)->toBe(1)
        ->and($commitment->period_type)->toBe('monthly');

    app(ConversionAdministration::class)->transition((string) $first->getKey(), 'rejected');

    expect($commitment->fresh()->committed_count)->toBe(0)
        ->and($commitment->fresh()->outstandingMinor())->toBe(0)
        ->and($first->fresh()->budget_committed_minor)->toBe(0);

    $third = secondAuditRecord($affiliate, $program, 'SEC-CNT-3');

    expect($third->budget_committed_minor)->toBe(1000);
});

test('daily budget periods scope commitments to the occurrence day', function (): void {
    [$program] = secondAuditProgram('second-audit-daily', [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'daily',
            'program_minor' => 1000,
        ],
    ]);
    $affiliate = secondAuditAffiliate('SEC005');

    $first = secondAuditRecord($affiliate, $program, 'SEC-DAY-1');

    expect($first->budget_committed_minor)->toBe(1000);

    $second = secondAuditRecord($affiliate, $program, 'SEC-DAY-2');

    expect($second->budget_committed_minor)->toBe(0)
        ->and($second->metadata['budget_exhausted'] ?? false)->toBeTrue();

    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->firstOrFail();

    expect($commitment->period_type)->toBe('daily')
        ->and($commitment->period_start)->toBe(CarbonImmutable::now()->toDateString());
});

test('replayed recording does not double-commit budget', function (): void {
    [$program] = secondAuditProgram('second-audit-replay', [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 10000,
        ],
    ]);
    $affiliate = secondAuditAffiliate('SEC006');

    $first = secondAuditRecord($affiliate, $program, 'SEC-RPL-1');
    $replay = secondAuditRecord($affiliate, $program, 'SEC-RPL-1');

    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->firstOrFail();

    expect($replay->getKey())->toBe($first->getKey())
        ->and($commitment->outstandingMinor())->toBe(1000)
        ->and($commitment->committed_count)->toBe(1);
});

test('versioned ceiling changes update the locked scope row', function (): void {
    [$program] = secondAuditProgram('second-audit-versioned', [
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 1000,
        ],
    ]);
    $affiliate = secondAuditAffiliate('SEC007');

    $first = secondAuditRecord($affiliate, $program, 'SEC-VER-1');

    expect($first->budget_committed_minor)->toBe(1000);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'budgets' => [
            'currency' => 'USD',
            'period' => 'monthly',
            'program_minor' => 5000,
        ],
    ]);
    $admin->activate($versionId, CarbonImmutable::now());

    $second = secondAuditRecord($affiliate, $program, 'SEC-VER-2');

    $commitment = AffiliateBudgetCommitment::query()
        ->where('scope_type', 'program')
        ->where('program_id', (string) $program->getKey())
        ->firstOrFail();

    expect($second->budget_committed_minor)->toBe(1000)
        ->and($commitment->ceiling_minor)->toBe(5000)
        ->and($commitment->outstandingMinor())->toBe(2000);
});

test('currency mismatches reconcile as discrepancies and cannot auto-resolve', function (): void {
    $affiliate = secondAuditAffiliate('SEC008');

    AffiliateConversion::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'SEC-CUR-1',
        'conversion_type' => 'purchase',
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => PendingConversion::class,
        'occurred_at' => CarbonImmutable::now()->subDay(),
    ]);

    bindSecondAuditSource([[
        'external_reference' => 'SEC-CUR-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'EUR',
    ]]);

    $reconciliation = app(ConversionReconciliation::class);

    expect($reconciliation->run())->toBe(1);

    $discrepancy = AffiliateReconciliationDiscrepancy::query()
        ->where('kind', 'incorrect_amount')
        ->firstOrFail();

    $resolution = $reconciliation->resolve((string) $discrepancy->getKey());

    expect($resolution['action'])->toBe('unresolved')
        ->and($discrepancy->fresh()->status)->toBe('open')
        ->and(AffiliateConversion::query()->where('external_reference', 'SEC-CUR-1')->count())->toBe(1);
});

test('stale evidence leaves discrepancies unresolved and stale recovery never duplicates', function (): void {
    $affiliate = secondAuditAffiliate('SEC009');

    bindSecondAuditSource([[
        'external_reference' => 'SEC-STALE-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
    ]]);

    expect(app(ConversionReconciliation::class)->run())->toBe(1);

    $discrepancy = AffiliateReconciliationDiscrepancy::query()->firstOrFail();

    bindSecondAuditSource([]);

    expect(app(ConversionReconciliation::class)->resolve((string) $discrepancy->getKey())['action'])->toBe('unresolved')
        ->and($discrepancy->fresh()->status)->toBe('open');

    bindSecondAuditSource([[
        'external_reference' => 'SEC-STALE-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
    ]]);

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'external_reference' => 'SEC-STALE-1',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    expect($data)->not->toBeNull();

    $resolution = app(ConversionReconciliation::class)->resolve((string) $discrepancy->getKey());

    expect($resolution['action'])->toBe('already_exists')
        ->and(AffiliateConversion::query()->where('external_reference', 'SEC-STALE-1')->where('conversion_type', 'purchase')->count())->toBe(1);
});
