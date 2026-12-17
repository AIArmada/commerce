<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;

function reconAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Recon Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function reconConversion(Affiliate $affiliate, string $reference, int $commissionMinor, string $status = PendingConversion::class): AffiliateConversion
{
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'external_reference' => $reference,
        'conversion_type' => 'purchase',
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => $commissionMinor,
        'commission_currency' => 'USD',
        'status' => $status,
        'occurred_at' => CarbonImmutable::now()->subDay(),
    ]);

    app(ApplyConversionAccounting::class)->handle($conversion);

    return $conversion->fresh();
}

function bindReconSource(array $rows): void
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

test('missing conversions are recorded once and recovered from evidence idempotently', function (): void {
    $affiliate = reconAffiliate('REC001');
    $program = AffiliateProgram::create([
        'name' => 'Reconciliation Program',
        'slug' => 'reconciliation-program-' . uniqid(),
        'status' => ProgramStatus::Active,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(3),
        'approved_at' => CarbonImmutable::now()->subDays(2),
    ]);

    bindReconSource([[
        'external_reference' => 'REC-MISSING-1',
        'affiliate_id' => (string) $affiliate->getKey(),
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'program_id' => (string) $program->getKey(),
        'occurred_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
    ]]);

    $reconciliation = app(ConversionReconciliation::class);

    expect($reconciliation->run())->toBe(1)
        ->and($reconciliation->run())->toBe(0)
        ->and(AffiliateReconciliationDiscrepancy::query()->count())->toBe(1);

    $discrepancy = AffiliateReconciliationDiscrepancy::query()->firstOrFail();
    $resolution = $reconciliation->resolve((string) $discrepancy->getKey());

    expect($resolution['action'])->toBe('created_conversion')
        ->and($discrepancy->fresh()->status)->toBe('resolved');

    $recovered = AffiliateConversion::query()->findOrFail($resolution['conversion_id']);

    expect($recovered->commission_minor)->toBe(1000)
        ->and($recovered->external_reference)->toBe('REC-MISSING-1');

    expect($reconciliation->resolve((string) $discrepancy->getKey())['action'])->toBe('created_conversion')
        ->and(AffiliateConversion::query()->where('external_reference', 'REC-MISSING-1')->count())->toBe(1);
});

test('incorrect amounts and missing refunds reconcile through adjustments', function (): void {
    $affiliate = reconAffiliate('REC002');
    reconConversion($affiliate, 'REC-WRONG-1', 900);

    $refundedAffiliate = reconAffiliate('REC003');
    reconConversion($refundedAffiliate, 'REC-REFUND-1', 1000);

    bindReconSource([
        [
            'external_reference' => 'REC-WRONG-1',
            'affiliate_id' => (string) $affiliate->getKey(),
            'value_minor' => 10000,
            'commission_minor' => 1000,
            'currency' => 'USD',
        ],
        [
            'external_reference' => 'REC-REFUND-1',
            'affiliate_id' => (string) $refundedAffiliate->getKey(),
            'value_minor' => 10000,
            'commission_minor' => 1000,
            'currency' => 'USD',
            'refunded_value_minor' => 10000,
            'refunded_commission_minor' => 1000,
        ],
    ]);

    $reconciliation = app(ConversionReconciliation::class);
    $reconciliation->run();

    $discrepancies = AffiliateReconciliationDiscrepancy::query()->orderBy('kind')->get();

    expect($discrepancies->pluck('kind')->all())->toBe(['incorrect_amount', 'missing_refund_reversal']);

    foreach ($discrepancies as $discrepancy) {
        $reconciliation->resolve((string) $discrepancy->getKey());
    }

    $wrong = AffiliateConversion::query()->where('external_reference', 'REC-WRONG-1')->where('conversion_type', 'purchase')->firstOrFail();
    $refund = AffiliateConversion::query()->where('external_reference', 'REC-REFUND-1')->where('conversion_type', 'purchase')->firstOrFail();

    expect((int) $wrong->commission_minor + (int) AffiliateConversion::query()->where('parent_conversion_id', $wrong->getKey())->sum('commission_minor'))->toBe(1000)
        ->and((int) $refund->commission_minor + (int) AffiliateConversion::query()->where('parent_conversion_id', $refund->getKey())->sum('commission_minor'))->toBe(0);
});

test('overdue qualified conversions surface as discrepancies and resolve by maturing', function (): void {
    $affiliate = reconAffiliate('REC004');
    $conversion = reconConversion($affiliate, 'REC-OVERDUE-1', 1000, QualifiedConversion::class);
    $conversion->forceFill(['mature_at' => CarbonImmutable::now()->subDay()])->save();

    bindReconSource([]);

    $reconciliation = app(ConversionReconciliation::class);
    $reconciliation->run();

    $discrepancy = AffiliateReconciliationDiscrepancy::query()->where('kind', 'overdue_processing')->firstOrFail();

    $reconciliation->resolve((string) $discrepancy->getKey());

    expect($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('overdue reconciliation retains one open discrepancy across later sweeps', function (): void {
    $affiliate = reconAffiliate('REC-STABLE');
    $conversion = reconConversion($affiliate, 'REC-STABLE-1', 1000, QualifiedConversion::class);
    $now = CarbonImmutable::now()->startOfSecond();
    $conversion->forceFill(['mature_at' => $now->subDay()])->save();
    bindReconSource([]);
    $reconciliation = app(ConversionReconciliation::class);

    CarbonImmutable::setTestNow($now);

    try {
        $reconciliation->run();
        CarbonImmutable::setTestNow($now->addSeconds(10));
        $reconciliation->run();

        expect(AffiliateReconciliationDiscrepancy::query()->where('conversion_id', $conversion->id)->where('kind', 'overdue_processing')->where('status', 'open')->count())->toBe(1);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('reconciliation refuses a refund larger than the net obligation', function (): void {
    $affiliate = reconAffiliate('REC-EXCESS-REFUND');
    $conversion = reconConversion($affiliate, 'REC-EXCESS-REFUND-1', 1000);
    bindReconSource([[
        'external_reference' => $conversion->external_reference,
        'affiliate_id' => $affiliate->id,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'currency' => 'USD',
        'refunded_value_minor' => 11000,
        'refunded_commission_minor' => 1100,
    ]]);

    $reconciliation = app(ConversionReconciliation::class);
    $reconciliation->run();
    $discrepancy = AffiliateReconciliationDiscrepancy::query()->where('conversion_id', $conversion->id)->where('kind', 'missing_refund_reversal')->sole();

    expect($reconciliation->resolve($discrepancy->id)['action'])->toBe('unresolved')
        ->and($discrepancy->fresh()->status)->toBe('open')
        ->and(AffiliateConversion::query()->where('parent_conversion_id', $conversion->id)->count())->toBe(0);
});
