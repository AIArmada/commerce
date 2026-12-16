<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Catalog\Actions\SyncSiteOffers;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\CreatorCommercialSummaryQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\LedgerSourceRef;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\Affiliates\Support\Catalog\CallbackPromotableProvider;
use AIArmada\Affiliates\Support\Catalog\PromotableRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

function combinedProgram(array $subjectKeys): AffiliateProgram
{
    $program = AffiliateProgram::create([
        'name' => 'Combined Integration Program',
        'slug' => 'combined-integration-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'cookie_lifetime_days' => 30,
    ]);

    foreach ($subjectKeys as $key) {
        AffiliateCommissionRule::create([
            'program_id' => $program->getKey(),
            'name' => 'Rule ' . $key,
            'rule_type' => CommissionRuleType::Product,
            'priority' => 90,
            'conditions' => ['product_id' => ['in' => [$key]]],
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 1500,
            'is_active' => true,
        ]);
    }

    return $program;
}

it('pages beyond the legacy snapshot cap through the real Affiliates catalog', function (): void {
    config(['affiliates.catalog.max_subjects' => 2, 'affiliate-network.sync.page_size' => 1]);
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'combined-cap-' . uniqid() . '.example']);
    $program = combinedProgram(['CAP-1', 'CAP-2', 'CAP-3']);

    $snapshot = app(MerchantCatalog::class)->snapshotById((string) $program->getKey());
    $result = app(SyncSiteOffers::class)->execute($site->toRecord(), (string) $program->getKey());

    expect($snapshot?->payload['subjects_complete'])->toBeFalse()
        ->and($snapshot?->payload['subjects_total'])->toBe(3)
        ->and($result['created'])->toBe(3)
        ->and($result['incomplete'])->toBeFalse()
        ->and($result['pages'])->toBe(3)
        ->and(AffiliateOffer::query()->where('site_id', $site->getKey())->count())->toBe(3);
});

it('uses one canonical revision across snapshot and subjects pages that tracks rule content', function (): void {
    $program = combinedProgram(['REV-1']);
    $catalog = app(MerchantCatalog::class);
    $before = $catalog->subjectsPage((string) $program->getKey(), null, 10);
    $snapshot = $catalog->snapshotById((string) $program->getKey());

    expect($before['complete'])->toBeTrue()
        ->and($snapshot?->payload['revision'])->toBe($before['revision']);

    AffiliateCommissionRule::query()->where('program_id', $program->getKey())->update(['commission_value' => 2200]);
    $after = $catalog->subjectsPage((string) $program->getKey(), null, 10);

    expect($after['revision'])->not->toBe($before['revision'])
        ->and($after['data'][0]['effective']['rate_bp'])->toBe(2200);
});

it('treats an unattested promotable provider as partial and never archives from it', function (): void {
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'combined-partial-' . uniqid() . '.example']);
    $program = combinedProgram(['REAL-1']);
    app(SyncSiteOffers::class)->execute($site->toRecord(), (string) $program->getKey());
    $existing = AffiliateOffer::query()->where('subject_key', 'REAL-1')->firstOrFail();

    app(PromotableRegistry::class)->register(new CallbackPromotableProvider(
        'network-partial-test',
        static fn (?string $programId): array => ['revision' => null, 'total' => null],
        static fn (?string $programId, ?string $after, int $limit): array => [[
            'subject_key' => 'UNATTESTED-1',
            'title' => 'Unattested',
            'url' => '/',
            'context' => ['product_id' => 'UNATTESTED-1'],
        ]],
    ));

    $result = app(SyncSiteOffers::class)->execute($site->toRecord(), (string) $program->getKey());

    expect($result['incomplete'])->toBeTrue()
        ->and($result['archived'])->toBe(0)
        ->and($existing->fresh()->status->value)->toBe('draft');
});

it('reads verified AffiliateLedger payment only for the exact leg identity and as of the period', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'COMB' . uniqid(),
        'name' => 'Combined Earner',
        'status' => AffiliateActive::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'combined-paid-' . uniqid() . '.example']);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
        'landing_url' => 'https://combined.example/paid',
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'currency' => 'MYR',
        'payout_operator' => 'affiliate-ledger',
    ]);
    $leg = app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: 'COMBINED-PAID-1',
        externalCommission: externalNetworkCommission($offer->id, 'COMBINED-PAID-1', 1000, 'MYR'),
        occurredAt: CarbonImmutable::now()->subDays(2)->startOfSecond(),
    );
    $paidAt = CarbonImmutable::now()->subHours(2)->startOfSecond();
    $mkConversion = function (string $legId, string $ref, string $sourceRef, string $confirmKey) use ($affiliate, $paidAt): AffiliateConversion {
        $payout = AffiliatePayout::forceCreate([
            'reference' => 'PAYOUT-' . $confirmKey,
            'status' => CompletedPayout::class,
            'total_minor' => 1000,
            'conversion_count' => 1,
            'currency' => 'MYR',
            'payee_type' => $affiliate->getMorphClass(),
            'payee_id' => $affiliate->getKey(),
            'paid_at' => $paidAt,
            'settlement_confirmation_key' => $confirmKey,
            'settlement_evidence' => ['bank_ref' => 'BANK-1'],
        ]);

        return AffiliateConversion::forceCreate([
            'affiliate_id' => (string) $affiliate->getKey(),
            'affiliate_code' => $affiliate->code,
            'affiliate_payout_id' => (string) $payout->getKey(),
            'external_reference' => $ref,
            'accepted_external_leg_id' => $legId,
            'source_ref' => $sourceRef,
            'conversion_type' => 'purchase',
            'subtotal_minor' => 10000,
            'value_minor' => 10000,
            'commission_minor' => 1000,
            'commission_currency' => 'MYR',
            'status' => PaidConversion::class,
            'paid_at' => $paidAt,
            'occurred_at' => CarbonImmutable::now()->subDays(2),
        ]);
    };
    $sourceRef = LedgerSourceRef::forLeg(null, null, $offer->id, $site->id);
    $mkConversion($leg->id, 'COMBINED-PAID-1', $sourceRef, 'CONFIRM-REAL-1');
    $mkConversion((string) Str::uuid(), 'COMBINED-PAID-1', 'offer:other-merchant', 'CONFIRM-OTHER-1');

    $query = app(CreatorCommercialSummaryQuery::class);
    $summary = $query->for((string) $affiliate->getKey())['MYR'];

    expect($summary->paidEvidenceUnknown)->toBeFalse()
        ->and($summary->verifiedPaidMinor)->toBe(1000)
        ->and($summary->outstandingMinor)->toBe(0);

    $beforePaid = $query->statementForPeriod((string) $affiliate->getKey(), 'MYR', CarbonImmutable::now()->subDays(3), CarbonImmutable::now()->subHours(3));
    $afterPaid = $query->statementForPeriod((string) $affiliate->getKey(), 'MYR', CarbonImmutable::now()->subDays(3), CarbonImmutable::now()->addMinute()->addHour());

    expect($beforePaid->verifiedPaidInPeriodMinor)->toBe(0)
        ->and($beforePaid->closingOutstandingMinor)->toBe(1000)
        ->and($afterPaid->verifiedPaidInPeriodMinor)->toBe(1000)
        ->and($afterPaid->closingOutstandingMinor)->toBe(0);
});
