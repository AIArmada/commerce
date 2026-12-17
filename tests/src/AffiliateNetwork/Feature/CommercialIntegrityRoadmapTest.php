<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\CreatorPayoutEvidenceReader;
use AIArmada\AffiliateNetwork\Contracts\MerchantFundingVerifier;
use AIArmada\AffiliateNetwork\Contracts\NotificationDispatcher;
use AIArmada\AffiliateNetwork\Data\CreatorPayoutEvidence;
use AIArmada\AffiliateNetwork\Data\ExternalCommissionOutcome;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NotificationPayload;
use AIArmada\AffiliateNetwork\Data\PayoutOperator;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Data\VerifiedMerchantDeposit;
use AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesCatalogDriver;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\FulfillConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordIntegrationSignal;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantFundingDeposit;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReserveConversionFunding;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RunSiteIntegrationHealth;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\SendFundingAlerts;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Http\Controllers\TestIntegrationEventController;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\CreatorPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\IntegrationHealthSignal;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingMovement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingReservation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\CreatorCommercialSummaryQuery;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\IntegrationHealthQuery;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\MerchantFundingSummaryQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\UpdateSite;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Api\ProgramSnapshot;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

function roadmapSite(array $attributes = []): AffiliateSite
{
    return AffiliateSite::factory()->verified()->create(array_merge([
        'domain' => 'roadmap-' . uniqid() . '.example',
        'budget_currency' => 'MYR',
    ], $attributes));
}

function roadmapOffer(AffiliateSite $site, array $attributes = []): AffiliateOffer
{
    return AffiliateOffer::factory()->published()->forSite($site)->create(array_merge([
        'landing_url' => 'https://roadmap.example/offer',
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
        'payout_operator' => PayoutOperator::HostManual,
    ], $attributes));
}

function roadmapLeg(AffiliateOffer $offer, string $reference, int $commissionMinor = 1000, ?string $affiliateId = null, ?CarbonImmutable $occurredAt = null): NetworkConversionLeg
{
    $affiliateId ??= (string) createTestAffiliate()->getKey();

    return app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: $affiliateId,
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: $reference,
        externalCommission: new ExternalCommissionOutcome((string) $offer->site_id, $reference, 'purchase', $commissionMinor, 'MYR', 'EVID-' . $reference),
        occurredAt: $occurredAt,
    );
}

it('records idempotent verified merchant deposits and enforces exact funding currency', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 1000, 'budget_currency' => null]);
    $verifier = new class implements MerchantFundingVerifier
    {
        public function verify(string $siteId, string $reference): ?VerifiedMerchantDeposit
        {
            return match ($reference) {
                'DEP-1' => new VerifiedMerchantDeposit($siteId, 'bank', 'TX-1', 'DEP-1', 5000, 'myr', CarbonImmutable::now()->subSecond()),
                'DEP-USD' => new VerifiedMerchantDeposit($siteId, 'bank', 'TX-2', 'DEP-USD', 5000, 'USD', CarbonImmutable::now()->subSecond()),
                default => null,
            };
        }
    };
    app()->instance(MerchantFundingVerifier::class, $verifier);

    $first = app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-1');
    $replay = app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-1');

    expect($first->id)->toBe($replay->id)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(6000)
        ->and($site->fresh()->budget_currency)->toBe('MYR')
        ->and(MerchantFundingMovement::query()->where('site_id', $site->id)->count())->toBe(1)
        ->and(fn () => app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-USD'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-UNKNOWN'))->toThrow(InvalidArgumentException::class, 'Independent verified merchant funding deposit evidence')
        ->and($site->fresh()->prepaid_balance_minor)->toBe(6000);
});

it('rejects conflicting merchant funding evidence reusing a recorded provider transaction', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 1000, 'budget_currency' => null]);
    app()->instance(MerchantFundingVerifier::class, new class implements MerchantFundingVerifier
    {
        public function verify(string $siteId, string $reference): ?VerifiedMerchantDeposit
        {
            return match ($reference) {
                'DEP-A' => new VerifiedMerchantDeposit($siteId, 'bank', 'TX-SHARED', 'DEP-A', 5000, 'MYR', CarbonImmutable::now()->subSecond()),
                'DEP-B' => new VerifiedMerchantDeposit($siteId, 'bank', 'TX-SHARED', 'DEP-B', 9000, 'MYR', CarbonImmutable::now()->subSecond()),
                default => null,
            };
        }
    });

    $first = app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-A');

    expect($first->amount_minor)->toBe(5000)
        ->and(fn () => app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-B'))
        ->toThrow(InvalidArgumentException::class, 'conflicts with the recorded deposit')
        ->and($site->fresh()->prepaid_balance_minor)->toBe(6000)
        ->and(MerchantFundingMovement::query()->where('site_id', $site->id)->count())->toBe(1);
});

it('tracks funding reservation, consumption and release without losing earned obligations', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 5000]);
    $offer = roadmapOffer($site);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $leg = roadmapLeg($offer, 'FUND-1', 1000, $affiliateId);

    expect($site->fresh()->prepaid_balance_minor)->toBe(4000)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $leg->id)->sole()->status)->toBe('reserved')
        ->and(MerchantFundingMovement::query()->where('site_id', $site->id)->where('type', 'reservation')->sole()->amount_minor)->toBe(-1000);

    app(FulfillConversionLeg::class)->execute($leg->id, 'MANUAL-PAY-1');

    expect(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $leg->id)->sole()->status)->toBe('consumed')
        ->and(MerchantFundingMovement::query()->where('site_id', $site->id)->where('type', 'consumption')->exists())->toBeTrue();

    $site->update(['new_commitments_blocked_at' => CarbonImmutable::now()]);

    expect(fn () => roadmapLeg($offer, 'FUND-2', 1000, $affiliateId))->toThrow(CapExceededException::class)
        ->and($leg->fresh()->status)->toBe(LegStatus::Posted)
        ->and($leg->fresh()->fulfilled_at)->not->toBeNull();

    $reversal = app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

    expect($reversal->status)->toBe(LegStatus::Reversed)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(5000)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $leg->id)->sole()->status)->toBe('released')
        ->and((int) MerchantFundingMovement::query()->where('site_id', $site->id)->where('type', 'release')->sum('amount_minor'))->toBe(1000);
});

it('enforces postpaid exposure limits without erasing existing obligations', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => null, 'exposure_limit_minor' => 1500]);
    $offer = roadmapOffer($site);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $first = roadmapLeg($offer, 'EXPO-1', 1000, $affiliateId);

    expect(fn () => roadmapLeg($offer, 'EXPO-2', 1000, $affiliateId))->toThrow(CapExceededException::class)
        ->and($first->fresh())->not->toBeNull()
        ->and(NetworkConversionLeg::query()->where('site_id', $site->id)->count())->toBe(1);
});

it('reports overdue aging and dispatches low funding and overdue alerts', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 0]);
    MerchantStatement::create([
        'owner_type' => $site->owner_type,
        'owner_id' => $site->owner_id,
        'site_id' => $site->id,
        'statement_number' => 'MS-OVERDUE-' . uniqid(),
        'status' => SettlementStatus::Issued,
        'currency' => 'MYR',
        'period_start' => CarbonImmutable::now()->subMonth(),
        'period_end' => CarbonImmutable::now()->subDays(10),
        'leg_count' => 1,
        'gross_revenue_minor' => 10000,
        'commission_minor' => 1000,
        'fee_minor' => 0,
        'payout_minor' => 1000,
        'issued_at' => CarbonImmutable::now()->subDays(10),
        'due_at' => CarbonImmutable::now()->subDays(5),
    ]);

    $summary = app(MerchantFundingSummaryQuery::class)->execute()[$site->id . '|MYR'];

    expect($summary['overdue_minor'])->toBe(1000)
        ->and($summary['aging_minor']['1_30'])->toBe(1000)
        ->and($summary['unresolved_statements'])->toBe(1);

    $calls = [];
    app()->instance(NotificationDispatcher::class, new class($calls) implements NotificationDispatcher
    {
        /** @param array<int, array<string, mixed>> $calls */
        public function __construct(private array &$calls) {}

        public function dispatchToUser(string $userId, ?string $email, string $purpose, string $subjectType, string $subjectId, string $idempotencyKey, NotificationPayload $payload): void
        {
            $this->calls[] = compact('purpose', 'subjectId', 'idempotencyKey', 'payload');
        }

        public function dispatchToOwner(?string $ownerType, string | int | null $ownerId, string $purpose, string $subjectType, string $subjectId, string $idempotencyKey, NotificationPayload $payload): void
        {
            $this->calls[] = compact('purpose', 'subjectId', 'idempotencyKey', 'payload');
        }
    });

    expect(app(SendFundingAlerts::class)->execute())->toBe(2)
        ->and($calls)->toHaveCount(2);
});

it('consolidates creator obligations by status, operator, merchant and partial payment', function (): void {
    $affiliate = createTestAffiliate();
    $siteA = roadmapSite(['domain' => 'creator-a-' . uniqid() . '.example']);
    $siteB = roadmapSite(['domain' => 'creator-b-' . uniqid() . '.example']);
    $offerA = roadmapOffer($siteA);
    $offerB = roadmapOffer($siteB);
    $make = fn (AffiliateOffer $offer, string $ref): NetworkConversionLeg => app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: $ref,
        externalCommission: new ExternalCommissionOutcome((string) $offer->site_id, $ref, 'purchase', 1000, 'MYR', 'EVID-' . $ref),
        occurredAt: CarbonImmutable::now()->subMinutes(5)->startOfSecond(),
    );
    $legA = $make($offerA, 'REC-A');
    $legB = $make($offerB, 'REC-B');
    app(FulfillConversionLeg::class)->execute($legB->id, 'PAID-LEDGER-B');
    app(ReverseConversionLeg::class)->execute($legA->id, 'refund');

    $legC = $make($offerB, 'REC-C');
    CreatorPayment::create([
        'leg_id' => $legC->id,
        'site_id' => $siteB->id,
        'affiliate_id' => (string) $affiliate->getKey(),
        'payer_reference' => 'payer',
        'provider' => 'bank',
        'transaction_id' => 'tx-partial',
        'reference' => 'PARTIAL-1',
        'amount_minor' => 400,
        'currency' => 'MYR',
        'confirmation_key' => hash('sha256', json_encode(['bank', 'tx-partial'], JSON_THROW_ON_ERROR)),
        'confirmed_at' => CarbonImmutable::now()->subMinute(),
    ]);
    CreatorPayment::create([
        'leg_id' => (string) Str::uuid(),
        'site_id' => $siteB->id,
        'affiliate_id' => (string) $affiliate->getKey(),
        'payer_reference' => 'payer',
        'provider' => 'bank',
        'transaction_id' => 'tx-unmatched',
        'reference' => 'UNMATCHED-1',
        'amount_minor' => 250,
        'currency' => 'MYR',
        'confirmation_key' => hash('sha256', json_encode(['bank', 'tx-unmatched'], JSON_THROW_ON_ERROR)),
        'confirmed_at' => CarbonImmutable::now()->subMinute(),
    ]);

    CreatorPayment::create([
        'leg_id' => $legC->id,
        'site_id' => $siteB->id,
        'affiliate_id' => (string) $affiliate->getKey(),
        'payer_reference' => 'payer',
        'provider' => 'bank',
        'transaction_id' => 'tx-invalid-confirmation',
        'reference' => 'INVALID-CONFIRMATION',
        'amount_minor' => 125,
        'currency' => 'MYR',
        'confirmation_key' => hash('sha256', 'invalid'),
        'confirmed_at' => CarbonImmutable::now()->subMinute(),
    ]);
    CreatorPayment::create([
        'leg_id' => $legC->id,
        'site_id' => $siteB->id,
        'affiliate_id' => (string) $affiliate->getKey(),
        'payer_reference' => 'payer',
        'provider' => 'bank',
        'transaction_id' => 'tx-premature',
        'reference' => 'PREMATURE',
        'amount_minor' => 75,
        'currency' => 'MYR',
        'confirmation_key' => hash('sha256', json_encode(['bank', 'tx-premature'], JSON_THROW_ON_ERROR)),
        'confirmed_at' => $legC->occurred_at->subMinute(),
    ]);

    $query = app(CreatorCommercialSummaryQuery::class);
    $summary = $query->for((string) $affiliate->getKey())['MYR'];
    $obligations = $query->obligations((string) $affiliate->getKey(), 'MYR');
    $breakdown = $query->breakdown((string) $affiliate->getKey(), 'MYR');
    $statement = $query->statementForPeriod((string) $affiliate->getKey(), 'MYR', CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addSecond());

    expect($summary->ledgerFulfilledMinor)->toBe(1000)
        ->and($summary->verifiedPaidMinor)->toBe(400)
        ->and($summary->outstandingMinor)->toBe(1600)
        ->and($summary->partialPaidMinor)->toBe(400)
        ->and($summary->unmatchedPaymentMinor)->toBe(450)
        ->and(collect($obligations)->pluck('statusBucket')->all())->toContain('reversed', 'ledger_fulfilled', 'payable')
        ->and($breakdown)->not->toBeEmpty()
        ->and($statement->verifiedPaidInPeriodMinor)->toBe(400)
        ->and($statement->currency)->toBe('MYR');
});

it('runs an isolated test-event self-test and distinguishes it from genuine merchant evidence', function (): void {
    $site = roadmapSite();
    $signal = app(RunSiteIntegrationHealth::class)->execute($site->id);

    expect($signal->kind)->toBe('health_check')
        ->and($signal->status)->toBe('passed')
        ->and($signal->details['checks'])->toBe(['conversion' => true, 'dedup' => true, 'reversal' => true])
        ->and($signal->details['mode'])->toBe('internal_self_test')
        ->and($signal->details['genuine_evidence'])->toBeFalse()
        ->and($signal->details['financial_effects'])->toBeFalse()
        ->and(NetworkConversionLeg::query()->withoutGlobalScopes()->where('site_id', $site->id)->count())->toBe(0)
        ->and(MerchantFundingMovement::query()->withoutOwnerScope()->where('site_id', $site->id)->count())->toBe(0)
        ->and(AffiliateOffer::query()->withoutGlobalScopes()->where('site_id', $site->id)->count())->toBe(0);

    $report = app(IntegrationHealthQuery::class)->forSite($site->id);
    expect($report['last_check_status'])->toBe('passed')
        ->and($report['last_success_at'])->not->toBeNull()
        ->and($report['last_self_test_at'])->not->toBeNull()
        ->and($report['last_genuine_activity_at'])->toBeNull()
        ->and($report['inactive'])->toBeTrue()
        ->and($report['inactive_reason'])->toBe('no_recent_genuine_merchant_activity');
});

it('accepts authenticated isolated merchant test events without financial side effects', function (): void {
    Route::post('/integration/test-events', TestIntegrationEventController::class)->name('test.integration-events');
    $site = roadmapSite(['catalog_token_encrypted' => encrypt('site-secret')]);
    $payload = ['site' => $site->id, 'kind' => 'conversion', 'external_reference' => 'TEST-EVT-1', 'revenue_minor' => 10000, 'commission_minor' => 1000, 'currency' => 'MYR'];

    $this->withToken('wrong-token')->postJson('/integration/test-events', $payload)->assertStatus(401);
    $first = $this->withToken('site-secret')->postJson('/integration/test-events', $payload)
        ->assertOk()
        ->assertJson(['test' => true, 'no_financial_effect' => true, 'genuine_evidence' => false, 'duplicate' => false]);
    $dedup = $this->withToken('site-secret')->postJson('/integration/test-events', $payload)
        ->assertOk()
        ->assertJson(['duplicate' => true]);
    $refund = $this->withToken('site-secret')->postJson('/integration/test-events', [
        'site' => $site->id, 'kind' => 'refund', 'external_reference' => 'TEST-EVT-1-REFUND', 'reverses_reference' => 'TEST-EVT-1', 'revenue_minor' => 10000, 'currency' => 'MYR',
    ])->assertOk()->assertJsonPath('result.commission_preview_minor', -1000);
    $this->withToken('site-secret')->postJson('/integration/test-events', array_merge($payload, ['commission_minor' => 2000]))->assertStatus(422);

    expect($first->json('result.commission_preview_minor'))->toBe(1000)
        ->and($dedup->json('result.signal_id'))->toBe($first->json('result.signal_id'))
        ->and($refund->json('test'))->toBeTrue()
        ->and(NetworkConversionLeg::query()->withoutGlobalScopes()->where('site_id', $site->id)->count())->toBe(0)
        ->and(MerchantFundingMovement::query()->withoutOwnerScope()->where('site_id', $site->id)->count())->toBe(0)
        ->and(IntegrationHealthSignal::query()->withoutOwnerScope()->where('site_id', $site->id)->where('kind', 'test_event')->count())->toBe(2);
});

it('isolates merchant test events per site', function (): void {
    Route::post('/integration/test-events', TestIntegrationEventController::class)->name('test.integration-events');

    $siteA = roadmapSite(['catalog_token_encrypted' => encrypt('site-secret')]);
    $siteB = roadmapSite(['catalog_token_encrypted' => encrypt('site-secret')]);

    $this->withToken('site-secret')->postJson('/integration/test-events', [
        'site' => $siteA->id, 'kind' => 'conversion', 'external_reference' => 'TEST-EVT-ISO', 'revenue_minor' => 10000, 'commission_minor' => 1000, 'currency' => 'MYR',
    ])->assertOk()->assertJson(['duplicate' => false]);

    $this->withToken('site-secret')->postJson('/integration/test-events', [
        'site' => $siteB->id, 'kind' => 'dedup', 'external_reference' => 'TEST-EVT-ISO', 'revenue_minor' => 10000, 'currency' => 'MYR',
    ])->assertStatus(422);

    $this->withToken('site-secret')->postJson('/integration/test-events', [
        'site' => $siteB->id, 'kind' => 'refund', 'external_reference' => 'TEST-EVT-ISO-REFUND', 'reverses_reference' => 'TEST-EVT-ISO', 'revenue_minor' => 10000, 'currency' => 'MYR',
    ])->assertStatus(422);

    $this->withToken('site-secret')->postJson('/integration/test-events', [
        'site' => $siteB->id, 'kind' => 'conversion', 'external_reference' => 'TEST-EVT-ISO', 'revenue_minor' => 20000, 'commission_minor' => 2000, 'currency' => 'MYR',
    ])->assertOk()->assertJson(['duplicate' => false]);

    expect(IntegrationHealthSignal::query()->withoutOwnerScope()->where('kind', 'test_event')->count())->toBe(2)
        ->and(NetworkConversionLeg::query()->withoutGlobalScopes()->whereIn('site_id', [$siteA->id, $siteB->id])->count())->toBe(0);
});

it('monitors failed requests and reports inactivity without treating it as proof of failure', function (): void {
    $site = roadmapSite();
    $signals = app(RecordIntegrationSignal::class);

    foreach (range(1, 3) as $i) {
        $signals->execute($site->id, 'request', 'failed', 'report:' . $i);
    }

    $calls = [];
    app()->instance(NotificationDispatcher::class, new class($calls) implements NotificationDispatcher
    {
        /** @param array<int, array<string, mixed>> $calls */
        public function __construct(private array &$calls) {}

        public function dispatchToUser(string $userId, ?string $email, string $purpose, string $subjectType, string $subjectId, string $idempotencyKey, NotificationPayload $payload): void
        {
            $this->calls[] = compact('purpose', 'subjectId', 'idempotencyKey', 'payload');
        }

        public function dispatchToOwner(?string $ownerType, string | int | null $ownerId, string $purpose, string $subjectType, string $subjectId, string $idempotencyKey, NotificationPayload $payload): void
        {
            $this->calls[] = compact('purpose', 'subjectId', 'idempotencyKey', 'payload');
        }
    });

    $this->artisan('affiliate-network:integration-health --site=' . $site->id)->assertExitCode(0);
    $report = app(IntegrationHealthQuery::class)->forSite($site->id);

    expect($report['recent_failure_count'])->toBe(3)
        ->and($report['inactive'])->toBeTrue()
        ->and($calls)->toHaveCount(2)
        ->and(collect($calls)->pluck('payload.context.type')->all())->toContain('failed_requests', 'inactivity');
});

it('enforces audit funding release exactness, adjustment linkage and settled exposure credit', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 5000]);
    $offer = roadmapOffer($site);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $leg = roadmapLeg($offer, 'AUDIT-FUND-1', 1000, $affiliateId);
    $adjustment = app(AdjustConversionLeg::class)->execute(
        (string) $leg->getKey(),
        'ADJ-1',
        1000,
        'positive correction',
        null,
        1400,
        'EVID-ADJ-1',
    );

    expect($site->fresh()->prepaid_balance_minor)->toBe(3600)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $adjustment->id)->sole()->status)->toBe('reserved');

    app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'refund');
    expect($site->fresh()->prepaid_balance_minor)->toBe(5000)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $leg->id)->sole()->status)->toBe('released')
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $adjustment->id)->sole()->status)->toBe('released');

    expect(fn () => app(ReserveConversionFunding::class)
        ->release((string) Str::uuid(), $site->id, 'MYR', 1000, CarbonImmutable::now(), spl_object_id((new NetworkConversionLeg)->getConnection())))
        ->toThrow(InvalidArgumentException::class);

    $postpaid = roadmapSite(['prepaid_balance_minor' => null, 'exposure_limit_minor' => 1500]);
    $postpaidOffer = roadmapOffer($postpaid);
    $settledLeg = roadmapLeg($postpaidOffer, 'SETTLE-EXPO-1', 1000, $affiliateId);
    $statement = app(GenerateMerchantStatement::class)->execute(
        $postpaid->id,
        'MYR',
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );
    app(IssueMerchantStatement::class)->execute((string) $statement->getKey());
    app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'PAY-SETTLED');

    $next = roadmapLeg($postpaidOffer, 'SETTLE-EXPO-2', 1000, $affiliateId);
    expect($settledLeg->fresh()->status)->toBe(LegStatus::Posted)
        ->and($next->commission_minor)->toBe(1000);

    $blocked = roadmapSite(['prepaid_balance_minor' => 5000]);
    $blockedOffer = roadmapOffer($blocked);
    $owed = roadmapLeg($blockedOffer, 'OWED-1', 1000, $affiliateId);
    $blocked->update(['new_commitments_blocked_at' => CarbonImmutable::now()]);

    $correction = app(AdjustConversionLeg::class)->execute(
        (string) $owed->getKey(),
        'OWED-ADJ',
        1000,
        'owed correction',
        null,
        1200,
        'EVID-OWED',
    );
    expect($correction->commission_minor)->toBe(200);
});

it('reconciles periodic creator statements as of period edges with exact payout reversals', function (): void {
    $affiliate = createTestAffiliate();
    $site = roadmapSite();
    $offer = roadmapOffer($site, ['network_fee_bp' => 2000]);
    $make = fn (string $ref, CarbonImmutable $at): NetworkConversionLeg => app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: $ref,
        externalCommission: new ExternalCommissionOutcome((string) $site->id, $ref, 'purchase', 1000, 'MYR', 'EVID-' . $ref),
        occurredAt: $at->startOfSecond(),
    );
    $old = $make('STMT-OLD', CarbonImmutable::now()->subDays(10));
    $current = $make('STMT-CUR', CarbonImmutable::now()->subHour());
    $reversed = $make('STMT-REV', CarbonImmutable::now()->subMinutes(30));
    app(FulfillConversionLeg::class)->execute($reversed->id, 'REV-FULFILL');
    app(ReverseConversionLeg::class)->execute($reversed->id, 'refund');
    CreatorPayment::create([
        'leg_id' => $current->id,
        'site_id' => $site->id,
        'affiliate_id' => (string) $affiliate->getKey(),
        'payer_reference' => 'payer',
        'provider' => 'bank',
        'transaction_id' => 'stmt-partial',
        'reference' => 'STMT-PARTIAL',
        'amount_minor' => 300,
        'currency' => 'MYR',
        'confirmation_key' => hash('sha256', json_encode(['bank', 'stmt-partial'], JSON_THROW_ON_ERROR)),
        'confirmed_at' => CarbonImmutable::now()->subMinute(),
    ]);

    $statement = app(CreatorCommercialSummaryQuery::class)->statementForPeriod(
        (string) $affiliate->getKey(),
        'MYR',
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addSecond(),
    );

    expect($statement->openingOutstandingMinor)->toBe(800)
        ->and($statement->earnedMinor)->toBe(1600)
        ->and($statement->reversedMinor)->toBe(800)
        ->and($statement->verifiedPaidInPeriodMinor)->toBe(300)
        ->and($statement->closingOutstandingMinor)->toBe(1300)
        ->and($statement->openingOutstandingMinor + $statement->earnedMinor - $statement->reversedMinor - $statement->verifiedPaidInPeriodMinor)->toBe($statement->closingOutstandingMinor);
});

it('separates creator breakdown currencies and marks AffiliateLedger paid evidence unknown until reader is bound', function (): void {
    $affiliate = createTestAffiliate();
    $site = roadmapSite(['prepaid_balance_minor' => null, 'budget_currency' => null]);
    $offer = roadmapOffer($site, ['currency' => null, 'rate_base_bp' => null]);
    $make = fn (string $ref, string $currency): NetworkConversionLeg => app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 10000,
        currency: $currency,
        externalReference: $ref,
        externalCommission: new ExternalCommissionOutcome((string) $site->id, $ref, 'purchase', 1000, $currency, 'EVID-' . $ref),
    );
    $myr = $make('CUR-MYR', 'MYR');
    $usd = $make('CUR-USD', 'USD');
    $query = app(CreatorCommercialSummaryQuery::class);
    $breakdown = $query->breakdown((string) $affiliate->getKey());

    expect($breakdown)->toHaveCount(2)
        ->and(collect($breakdown)->pluck('currency')->sort()->values()->all())->toBe(['MYR', 'USD']);

    $ledgerSite = roadmapSite(['prepaid_balance_minor' => null]);
    $ledgerOffer = roadmapOffer($ledgerSite, ['payout_operator' => PayoutOperator::AffiliateLedger]);
    $ledgerLeg = roadmapLeg($ledgerOffer, 'LEDGER-EVID-1', 1000, (string) $affiliate->getKey(), CarbonImmutable::now()->subMinutes(5));
    app()->instance(CreatorPayoutEvidenceReader::class, new class implements CreatorPayoutEvidenceReader
    {
        public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null, ?CarbonImmutable $asOf = null): ?array
        {
            return null;
        }
    });
    $withoutReader = app(CreatorCommercialSummaryQuery::class)->for((string) $affiliate->getKey())['MYR'];

    expect($withoutReader->paidEvidenceUnknown)->toBeTrue()
        ->and($withoutReader->verifiedPaidMinor)->toBe(0);

    app()->instance(CreatorPayoutEvidenceReader::class, new class($ledgerLeg->id) implements CreatorPayoutEvidenceReader
    {
        public function __construct(private readonly string $legId) {}

        public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null, ?CarbonImmutable $asOf = null): ?array
        {
            return $currency === 'MYR' && $legId === $this->legId ? [new CreatorPayoutEvidence($this->legId, 'LEDGER-EVID-1', 500, 'MYR', CarbonImmutable::now()->subMinute(), 'PAYOUT-EVID-1')] : [];
        }
    });
    $withReader = app(CreatorCommercialSummaryQuery::class)->for((string) $affiliate->getKey())['MYR'];

    expect($withReader->paidEvidenceUnknown)->toBeFalse()
        ->and($withReader->verifiedPaidMinor)->toBe(500);
});

it('uses the required Affiliates paged catalog seam', function (): void {
    $site = roadmapSite();
    $catalog = new class implements MerchantCatalog
    {
        public function previewById(string $programId): ProgramSnapshot
        {
            throw new RuntimeException('unused');
        }

        public function mirrorableProgramIds(int $limit = 100): array
        {
            return [];
        }

        public function availablePrograms(): array
        {
            return [];
        }

        public function snapshotById(string $programId): ?ProgramSnapshot
        {
            return new ProgramSnapshot($programId, 'MYR', ['version' => 'v2', 'program_id' => $programId, 'creatives' => [], 'revision' => 'rev-1']);
        }

        public function subjectsPage(string $programId, ?string $cursor = null, int $limit = 100): array
        {
            return ['data' => [['subject_key' => 'PAGED-1']], 'next_cursor' => 'next', 'has_more' => true, 'complete' => false, 'total' => 2, 'revision' => 'rev-1'];
        }

        public function availableProgramsPage(?string $cursor = null, int $limit = 100): array
        {
            return ['data' => [['program_id' => 'program-a']], 'next_cursor' => null, 'has_more' => false, 'complete' => true, 'total' => 1, 'revision' => 'rev-a'];
        }
    };
    $driver = new AffiliatesCatalogDriver($catalog);
    $endpoint = $site->toRecord()->toCatalogEndpoint();

    $page = $driver->snapshotPage($endpoint, 'program-a', null, 1);
    $programs = $driver->programIdsPage($endpoint, null, 1);

    expect($page->nextCursor)->toBe('next')
        ->and($page->snapshot['revision'])->toBe('rev-1')
        ->and($page->snapshot['subjects'][0]['subject_key'])->toBe('PAGED-1')
        ->and($programs->programIds)->toBe(['program-a'])
        ->and($programs->revision)->toBe('rev-a')
        ->and($programs->complete)->toBeTrue();
});

it('reconciles AffiliateLedger statements with reader-verified paid evidence as of period edges', function (): void {
    $affiliate = createTestAffiliate();
    $site = roadmapSite(['prepaid_balance_minor' => null]);
    $offer = roadmapOffer($site, ['payout_operator' => PayoutOperator::AffiliateLedger]);
    $leg = app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: 'LEDGER-STMT-1',
        externalCommission: new ExternalCommissionOutcome((string) $site->id, 'LEDGER-STMT-1', 'purchase', 1000, 'MYR', 'EVID-LEDGER-STMT-1'),
        occurredAt: CarbonImmutable::now()->subMinutes(5),
    );
    app()->instance(CreatorPayoutEvidenceReader::class, new class($leg->id) implements CreatorPayoutEvidenceReader
    {
        public function __construct(private readonly string $legId) {}

        public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null, ?CarbonImmutable $asOf = null): ?array
        {
            return $legId === $this->legId ? [new CreatorPayoutEvidence($this->legId, $externalReference, 400, 'MYR', CarbonImmutable::now()->subMinute(), 'LEDGER-CONFIRM-1')] : [];
        }
    });

    $statement = app(CreatorCommercialSummaryQuery::class)->statementForPeriod(
        (string) $affiliate->getKey(),
        'MYR',
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addSecond(),
    );

    expect($statement->earnedMinor)->toBe(1000)
        ->and($statement->verifiedPaidInPeriodMinor)->toBe(400)
        ->and($statement->closingOutstandingMinor)->toBe(600);
});

it('conserves cash across paid-then-partially-refunded and paid-then-fully-reversed ledger obligations', function (): void {
    $affiliate = createTestAffiliate();
    $site = roadmapSite(['prepaid_balance_minor' => null]);
    $offer = roadmapOffer($site, ['payout_operator' => PayoutOperator::AffiliateLedger]);
    $make = fn (string $ref): NetworkConversionLeg => app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: $ref,
        externalCommission: new ExternalCommissionOutcome((string) $site->id, $ref, 'purchase', 1000, 'MYR', 'EVID-' . $ref),
        occurredAt: CarbonImmutable::now()->subMinutes(5),
    );
    $partial = $make('LEDGER-PARTIAL-REFUND');
    $full = $make('LEDGER-FULL-REFUND');
    app(FulfillConversionLeg::class)->execute($full->id, 'LEDGER-FULFILL-FULL');
    app(ReverseConversionLeg::class)->execute($full->id, 'refund');

    app()->instance(CreatorPayoutEvidenceReader::class, new class($partial->id, $full->id) implements CreatorPayoutEvidenceReader
    {
        public function __construct(private readonly string $partialLegId, private readonly string $fullLegId) {}

        public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null, ?CarbonImmutable $asOf = null): ?array
        {
            $at = CarbonImmutable::now()->subMinute();

            if ($legId === $this->partialLegId) {
                return [
                    new CreatorPayoutEvidence($legId, $externalReference, 1000, 'MYR', $at, 'CONF-PARTIAL'),
                    new CreatorPayoutEvidence($legId, $externalReference, -400, 'MYR', $at, 'CONF-PARTIAL-ADJ'),
                ];
            }

            if ($legId === $this->fullLegId) {
                return [new CreatorPayoutEvidence($legId, $externalReference, 1000, 'MYR', $at, 'CONF-FULL')];
            }

            return [];
        }
    });

    $query = app(CreatorCommercialSummaryQuery::class);
    $obligations = collect($query->obligations((string) $affiliate->getKey(), 'MYR'))->keyBy('legId');
    $summary = $query->for((string) $affiliate->getKey())['MYR'];

    expect($obligations[$partial->id]->netPayoutMinor)->toBe(1000)
        ->and($obligations[$partial->id]->grossPaidMinor)->toBe(1000)
        ->and($obligations[$partial->id]->refundedMinor)->toBe(-400)
        ->and($obligations[$partial->id]->verifiedPaidMinor)->toBe(600)
        ->and($obligations[$partial->id]->outstandingMinor)->toBe(400)
        ->and($obligations[$full->id]->netPayoutMinor)->toBe(0)
        ->and($obligations[$full->id]->verifiedPaidMinor)->toBe(1000)
        ->and($obligations[$full->id]->overpaidMinor)->toBe(1000)
        ->and($obligations[$full->id]->outstandingMinor)->toBe(0)
        ->and($summary->verifiedPaidMinor)->toBe(1600)
        ->and($summary->overpaidMinor)->toBe(1000)
        ->and($summary->outstandingMinor)->toBe(400);
});

it('keeps host-manual cash paid visible in its period after a later reversal', function (): void {
    $at = CarbonImmutable::now()->startOfSecond();
    $affiliate = createTestAffiliate();
    $site = roadmapSite(['prepaid_balance_minor' => null]);
    $offer = roadmapOffer($site);
    $leg = app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 10000,
        currency: 'MYR',
        externalReference: 'HOST-PAID-REVERSED',
        externalCommission: new ExternalCommissionOutcome((string) $site->id, 'HOST-PAID-REVERSED', 'purchase', 1000, 'MYR', 'EVID-HOST-PAID-REVERSED'),
        occurredAt: $at->subDays(5),
    );
    CreatorPayment::create([
        'leg_id' => $leg->id,
        'site_id' => $site->id,
        'affiliate_id' => (string) $affiliate->getKey(),
        'payer_reference' => 'payer',
        'provider' => 'bank',
        'transaction_id' => 'host-paid-reversed',
        'reference' => 'HOST-PAID-REVERSED-REF',
        'amount_minor' => 1000,
        'currency' => 'MYR',
        'confirmation_key' => hash('sha256', json_encode(['bank', 'host-paid-reversed'], JSON_THROW_ON_ERROR)),
        'confirmed_at' => $at->subDays(4),
    ]);
    app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

    $query = app(CreatorCommercialSummaryQuery::class);
    $summary = $query->for((string) $affiliate->getKey())['MYR'];
    $paidPeriod = $query->statementForPeriod((string) $affiliate->getKey(), 'MYR', $at->subDays(5), $at->subDays(3)->endOfDay());
    $reversalPeriod = $query->statementForPeriod((string) $affiliate->getKey(), 'MYR', $at->subDays(2), $at->addHours(1));

    expect($summary->verifiedPaidMinor)->toBe(1000)
        ->and($summary->overpaidMinor)->toBe(1000)
        ->and($summary->outstandingMinor)->toBe(0)
        ->and($paidPeriod->verifiedPaidInPeriodMinor)->toBe(1000)
        ->and($paidPeriod->closingOutstandingMinor)->toBe(0)
        ->and($paidPeriod->obligations[0]->statusBucket)->toBe('payable')
        ->and($paidPeriod->obligations[0]->netPayoutMinor)->toBe(1000)
        ->and($paidPeriod->obligations[0]->verifiedPaidMinor)->toBe(1000)
        ->and($paidPeriod->obligations[0]->overpaidMinor)->toBe(0)
        ->and($reversalPeriod->reversedMinor)->toBe(1000)
        ->and($reversalPeriod->verifiedPaidInPeriodMinor)->toBe(0)
        ->and($reversalPeriod->closingOutstandingMinor)->toBe(0)
        ->and($reversalPeriod->closingOverpaidMinor)->toBe(1000)
        ->and($reversalPeriod->openingOutstandingMinor - $reversalPeriod->openingOverpaidMinor + $reversalPeriod->earnedMinor - $reversalPeriod->reversedMinor - $reversalPeriod->verifiedPaidInPeriodMinor)
        ->toBe($reversalPeriod->closingOutstandingMinor - $reversalPeriod->closingOverpaidMinor);
});

it('never credits phantom funding for postpaid obligations reversed after a later deposit', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => null, 'budget_currency' => null]);
    $offer = roadmapOffer($site, ['currency' => null]);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $leg = roadmapLeg($offer, 'PHANTOM-1', 1000, $affiliateId);

    expect(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $leg->id)->sole()->funded_minor)->toBe(0);

    app()->instance(MerchantFundingVerifier::class, new class implements MerchantFundingVerifier
    {
        public function verify(string $siteId, string $reference): ?VerifiedMerchantDeposit
        {
            return new VerifiedMerchantDeposit($siteId, 'bank', 'TX-PHANTOM', $reference, 500, 'MYR', CarbonImmutable::now()->subSecond());
        }
    });
    app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-PHANTOM-1');
    expect($site->fresh()->prepaid_balance_minor)->toBe(500);

    app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

    expect($site->fresh()->prepaid_balance_minor)->toBe(500)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $leg->id)->sole()->status)->toBe('released')
        ->and(MerchantFundingMovement::query()->withoutOwnerScope()->where('site_id', $site->id)->where('type', 'release')->sum('amount_minor'))->toBe(0);
});

it('releases only frozen funded amounts across prepaid adjustments, mode transition and duplicate reversal', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 5000]);
    $offer = roadmapOffer($site);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $leg = roadmapLeg($offer, 'FROZEN-1', 1000, $affiliateId);

    $up = app(AdjustConversionLeg::class)->execute($leg->id, 'FROZEN-UP', 400, 'correction', null, 1400, 'EVID-FROZEN-UP');
    $down = app(AdjustConversionLeg::class)->execute($leg->id, 'FROZEN-DOWN', -300, 'correction', null, 1100, 'EVID-FROZEN-DOWN');

    expect($site->fresh()->prepaid_balance_minor)->toBe(3900)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $leg->id)->sole()->funded_minor)->toBe(1000)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $up->id)->sole()->funded_minor)->toBe(400);

    $first = app(ReverseConversionLeg::class)->execute($leg->id, 'refund');
    $second = app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

    expect($second->id)->toBe($first->id)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(5000)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $down->id)->exists())->toBeFalse();
});

it('blocks direct site edits to prepaid balance and funding currency', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 1000]);

    app(UpdateSite::class)->execute($site, [
        'name' => $site->name,
        'domain' => $site->domain,
        'prepaid_balance_minor' => 999999,
        'budget_currency' => 'USD',
    ]);

    expect($site->fresh()->prepaid_balance_minor)->toBe(1000)
        ->and($site->fresh()->budget_currency)->toBe('MYR');
});

it('credits only funded exposure when correcting a postpaid obligation after a verified deposit', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => null, 'budget_currency' => null]);
    $offer = roadmapOffer($site, ['currency' => null]);
    $leg = roadmapLeg($offer, 'MIXED-FUNDING', 1000);

    app()->instance(MerchantFundingVerifier::class, new class implements MerchantFundingVerifier
    {
        public function verify(string $siteId, string $reference): ?VerifiedMerchantDeposit
        {
            return new VerifiedMerchantDeposit($siteId, 'bank', 'TX-MIXED-FUNDING', $reference, 500, 'MYR', CarbonImmutable::now()->subSecond());
        }
    });
    app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-MIXED-FUNDING');

    $adjust = app(AdjustConversionLeg::class);
    $first = $adjust->execute($leg->id, 'MIXED-DOWN-1', -100, 'correction', null, 900, 'EVID-MIXED-DOWN-1');
    $replay = $adjust->execute($leg->id, 'MIXED-DOWN-1', -100, 'correction', null, 900, 'EVID-MIXED-DOWN-1');

    expect($replay->id)->toBe($first->id)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(500)
        ->and(MerchantFundingMovement::query()->withoutOwnerScope()->where('leg_id', $first->id)->where('type', 'adjustment')->exists())->toBeFalse();

    $up = $adjust->execute($leg->id, 'MIXED-UP', 400, 'correction', null, 1300, 'EVID-MIXED-UP');

    expect($site->fresh()->prepaid_balance_minor)->toBe(100)
        ->and(MerchantFundingReservation::query()->withoutOwnerScope()->where('leg_id', $up->id)->sole()->funded_minor)->toBe(400);

    $down = $adjust->execute($leg->id, 'MIXED-DOWN-2', -1000, 'correction', null, 300, 'EVID-MIXED-DOWN-2');

    expect($site->fresh()->prepaid_balance_minor)->toBe(200)
        ->and(MerchantFundingMovement::query()->withoutOwnerScope()->where('leg_id', $down->id)->where('type', 'adjustment')->sole()->amount_minor)->toBe(100);

    $final = $adjust->execute($leg->id, 'MIXED-DOWN-3', -300, 'correction', null, 0, 'EVID-MIXED-DOWN-3');

    expect($site->fresh()->prepaid_balance_minor)->toBe(500)
        ->and(MerchantFundingMovement::query()->withoutOwnerScope()->where('leg_id', $final->id)->where('type', 'adjustment')->sole()->amount_minor)->toBe(300);

    $reversed = app(ReverseConversionLeg::class)->execute($leg->id, 'refund');
    $duplicate = app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

    expect($duplicate->id)->toBe($reversed->id)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(500)
        ->and((int) MerchantFundingMovement::query()->withoutOwnerScope()->where('site_id', $site->id)->sum('amount_minor'))->toBe(500);
});

it('preserves old postpaid currency refunds after prepaid funding is established in another currency', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => null, 'budget_currency' => null]);
    $offer = roadmapOffer($site, ['currency' => 'USD']);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $leg = app(PostConversionLeg::class)->execute(
        offerId: $offer->id,
        affiliateId: $affiliateId,
        revenueMinor: 10000,
        currency: 'USD',
        externalReference: 'OLD-USD',
        externalCommission: new ExternalCommissionOutcome((string) $site->id, 'OLD-USD', 'purchase', 1000, 'USD', 'EVID-OLD-USD'),
    );

    app()->instance(MerchantFundingVerifier::class, new class implements MerchantFundingVerifier
    {
        public function verify(string $siteId, string $reference): ?VerifiedMerchantDeposit
        {
            return new VerifiedMerchantDeposit($siteId, 'bank', 'TX-OLD-USD', $reference, 500, 'MYR', CarbonImmutable::now()->subSecond());
        }
    });
    app(RecordMerchantFundingDeposit::class)->execute($site->id, 'DEP-OLD-USD');
    $adjustment = app(AdjustConversionLeg::class)->execute($leg->id, 'USD-PARTIAL', -100, 'refund', null, 900, 'EVID-USD-PARTIAL');

    expect($adjustment->commission_minor)->toBe(-100)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(500)
        ->and($site->fresh()->budget_currency)->toBe('MYR');

    app(ReverseConversionLeg::class)->execute($leg->id, 'refund');
    $release = MerchantFundingMovement::query()->withoutOwnerScope()->where('leg_id', $leg->id)->where('type', 'release')->sole();

    expect($release->currency)->toBe('USD')
        ->and($release->amount_minor)->toBe(0)
        ->and($release->balance_after_minor)->toBeNull()
        ->and($site->fresh()->prepaid_balance_minor)->toBe(500)
        ->and($leg->fresh()->status)->toBe(LegStatus::Reversed);
});

it('refuses inconsistent custom ledger receipts for both current and historical reconciliation', function (string $mismatch): void {
    $affiliate = createTestAffiliate();
    $site = roadmapSite(['prepaid_balance_minor' => null]);
    $offer = roadmapOffer($site, ['payout_operator' => PayoutOperator::AffiliateLedger]);
    $leg = roadmapLeg($offer, 'INVALID-READER', 1000, (string) $affiliate->getKey(), CarbonImmutable::now()->subHour());
    $at = $leg->occurred_at->addMinute();

    app()->instance(CreatorPayoutEvidenceReader::class, new class($mismatch, $at) implements CreatorPayoutEvidenceReader
    {
        public function __construct(private readonly string $mismatch, private readonly CarbonImmutable $at) {}

        public function payoutsForObligation(string $affiliateId, string $legId, string $externalReference, string $currency, ?string $sourceReference = null, ?string $managedProgramId = null, ?CarbonImmutable $asOf = null): ?array
        {
            return [new CreatorPayoutEvidence(
                $this->mismatch === 'leg' ? 'other-leg' : $legId,
                $this->mismatch === 'reference' ? 'other-reference' : $externalReference,
                500,
                $this->mismatch === 'currency' ? 'USD' : $currency,
                $this->mismatch === 'chronology' ? $this->at->subMinutes(2) : $this->at,
                'INDEPENDENT-PAYMENT',
            )];
        }
    });

    $query = app(CreatorCommercialSummaryQuery::class);
    $summary = $query->for((string) $affiliate->getKey())['MYR'];

    expect($summary->paidEvidenceUnknown)->toBeTrue()
        ->and($summary->verifiedPaidMinor)->toBe(0)
        ->and(fn () => $query->statementForPeriod((string) $affiliate->getKey(), 'MYR', $leg->occurred_at->subSecond(), CarbonImmutable::now()))
        ->toThrow(RuntimeException::class, 'cannot be attested');
})->with(['leg', 'reference', 'currency', 'chronology']);

it('reports actual outstanding merchant funding in every statement currency', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => 0]);

    foreach ([['MYR', 1000, 1000], ['USD', 1800, 300]] as [$currency, $amount, $received]) {
        MerchantStatement::create([
            'owner_type' => $site->owner_type,
            'owner_id' => $site->owner_id,
            'site_id' => $site->id,
            'statement_number' => 'MS-MULTI-' . $currency . '-' . uniqid(),
            'status' => SettlementStatus::Issued,
            'currency' => $currency,
            'period_start' => CarbonImmutable::now()->subMonth(),
            'period_end' => CarbonImmutable::now()->subDays(10),
            'leg_count' => 1,
            'gross_revenue_minor' => $amount * 10,
            'commission_minor' => $amount,
            'received_minor' => $received,
            'fee_minor' => 0,
            'payout_minor' => $amount,
            'issued_at' => CarbonImmutable::now()->subDays(10),
            'due_at' => CarbonImmutable::now()->subDays(5),
        ]);
    }

    $summaries = app(MerchantFundingSummaryQuery::class)->execute();
    $myr = $summaries[$site->id . '|MYR'];
    $usd = $summaries[$site->id . '|USD'];

    expect($myr['overdue_minor'])->toBe(0)
        ->and($myr['unresolved_statements'])->toBe(0)
        ->and($myr['exposure_minor'])->toBe(0)
        ->and($usd['overdue_minor'])->toBe(1500)
        ->and($usd['unresolved_statements'])->toBe(1)
        ->and($usd['exposure_minor'])->toBe(1500)
        ->and($usd['prepaid_balance_minor'])->toBeNull();
});

it('recovers duplicate integration signals through a savepoint without exposing another site', function (): void {
    $site = roadmapSite();
    $other = roadmapSite();
    $signals = app(RecordIntegrationSignal::class);
    $connection = (new IntegrationHealthSignal)->getConnection();
    $key = 'integration-signal:' . $site->id;

    $connection->transaction(function () use ($signals, $site, $other, $key): void {
        $first = $signals->execute($site->id, 'test_event', 'simulated_conversion', 'first', idempotencyKey: $key);
        $replay = $signals->execute($site->id, 'test_event', 'simulated_conversion', 'first', idempotencyKey: $key);

        expect($first->wasRecentlyCreated)->toBeTrue()
            ->and($replay->wasRecentlyCreated)->toBeFalse()
            ->and($replay->id)->toBe($first->id)
            ->and(fn () => $signals->execute($other->id, 'test_event', 'simulated_conversion', 'other', idempotencyKey: $key))->toThrow(UniqueConstraintViolationException::class)
            ->and(IntegrationHealthSignal::query()->where('idempotency_key', $key)->count())->toBe(1)
            ->and($signals->execute($other->id, 'request', 'failed', 'next')->exists)->toBeTrue();
    });
});

it('authorizes merchant funding before calling the verifier and rejects malformed deposit evidence', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $site = OwnerContext::withOwner($owner, fn (): AffiliateSite => AffiliateSite::factory()->verified()->forOwner($owner)->create([
        'prepaid_balance_minor' => 0,
        'budget_currency' => 'MYR',
    ]));
    $verifier = new class implements MerchantFundingVerifier
    {
        public int $calls = 0;

        public function verify(string $siteId, string $reference): ?VerifiedMerchantDeposit
        {
            $this->calls++;

            return new VerifiedMerchantDeposit(
                $siteId,
                $reference === 'BAD-PROVIDER' ? '' : 'bank',
                $reference === 'BAD-TRANSACTION' ? '' : 'tx-' . $reference,
                $reference,
                1000,
                $reference === 'BAD-CURRENCY' ? 'XX' : 'MYR',
                CarbonImmutable::now()->subSecond(),
            );
        }
    };
    app()->instance(MerchantFundingVerifier::class, $verifier);

    OwnerContext::withOwner($other, fn () => expect(fn () => app(RecordMerchantFundingDeposit::class)->execute($site->id, 'PROBE'))->toThrow(AuthorizationException::class));
    expect($verifier->calls)->toBe(0);

    OwnerContext::withOwner($owner, function () use ($site, $verifier): void {
        foreach (['BAD-PROVIDER', 'BAD-TRANSACTION', 'BAD-CURRENCY'] as $reference) {
            expect(fn () => app(RecordMerchantFundingDeposit::class)->execute($site->id, $reference))->toThrow(InvalidArgumentException::class);
        }

        expect($verifier->calls)->toBe(3)
            ->and($site->fresh()->prepaid_balance_minor)->toBe(0)
            ->and(MerchantFundingMovement::query()->where('site_id', $site->id)->count())->toBe(0);
    });
});

it('allows new commitments with overdue zero and credit statements but rejects actual arrears', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => null]);
    $offer = roadmapOffer($site);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $at = CarbonImmutable::now()->startOfSecond();
    config()->set('affiliate-network.funding.block_new_commitments_when_overdue', true);

    $issue = function (string $reference, int $commission) use ($site, $at): void {
        MerchantStatement::create([
            'owner_type' => $site->owner_type,
            'owner_id' => $site->owner_id,
            'site_id' => $site->id,
            'statement_number' => $reference,
            'status' => SettlementStatus::Issued,
            'currency' => 'MYR',
            'period_start' => $at->subMonth(),
            'period_end' => $at->subDays(10),
            'commission_minor' => $commission,
            'payout_minor' => $commission,
            'issued_at' => $at->subDays(10),
            'due_at' => $at->subDays(5),
        ]);
    };

    $issue('MS-ZERO-OVERDUE', 0);
    $issue('MS-CREDIT-OVERDUE', -1000);
    expect(roadmapLeg($offer, 'ZERO-CREDIT-ALLOWED', 500, $affiliateId)->commission_minor)->toBe(500);

    $issue('MS-DEBT-OVERDUE', 1000);
    expect(fn () => roadmapLeg($offer, 'DEBT-BLOCKED', 500, $affiliateId))->toThrow(CapExceededException::class);
});

it('includes unstatemented reversal credit in postpaid exposure before the next statement', function (): void {
    $site = roadmapSite(['prepaid_balance_minor' => null, 'exposure_limit_minor' => 1000]);
    $offer = roadmapOffer($site);
    $affiliateId = (string) createTestAffiliate()->getKey();
    $at = CarbonImmutable::now()->startOfSecond();
    $leg = roadmapLeg($offer, 'EXPOSURE-REVERSED-1', 1000, $affiliateId, $at->subHour());
    $statement = app(GenerateMerchantStatement::class)->execute($site->id, 'MYR', $at->subDay(), $at->addDay());
    app(IssueMerchantStatement::class)->execute($statement->id);
    $funding = app(ReserveConversionFunding::class);

    expect($funding->openExposureMinor($site->id, 'MYR'))->toBe(1000);

    app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

    expect($funding->openExposureMinor($site->id, 'MYR'))->toBe(0)
        ->and(roadmapLeg($offer, 'EXPOSURE-REVERSED-2', 500, $affiliateId)->commission_minor)->toBe(500)
        ->and($funding->openExposureMinor($site->id, 'MYR'))->toBe(500);
});

it('isolates integration health by site owner and historical cutoff', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $site = OwnerContext::withOwner($owner, fn (): AffiliateSite => AffiliateSite::factory()->verified()->forOwner($owner)->create());
    $at = CarbonImmutable::now()->subHours(2)->startOfSecond();

    OwnerContext::withOwner($other, function () use ($site): void {
        expect(fn () => app(IntegrationHealthQuery::class)->forSite($site->id))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(RunSiteIntegrationHealth::class)->execute($site->id))->toThrow(InvalidArgumentException::class);
    });

    OwnerContext::withOwner($owner, function () use ($site, $at): void {
        expect(IntegrationHealthSignal::query()->where('site_id', $site->id)->count())->toBe(0);
        $signals = app(RecordIntegrationSignal::class);

        try {
            CarbonImmutable::setTestNow($at->subHour());
            $signals->execute($site->id, 'request', 'failed', 'before-cutoff');
            CarbonImmutable::setTestNow($at->addHour());
            $signals->execute($site->id, 'request', 'failed', 'after-cutoff');
            $signals->execute($site->id, 'request', 'success', 'after-success');
        } finally {
            CarbonImmutable::setTestNow();
        }

        $historical = app(IntegrationHealthQuery::class)->forSite($site->id, $at);
        expect($historical['recent_failure_count'])->toBe(1)
            ->and($historical['last_activity_at'])->toBe($at->subHour()->toIso8601String())
            ->and($historical['last_genuine_activity_at'])->toBeNull()
            ->and($historical['inactive'])->toBeTrue();
    });
});
