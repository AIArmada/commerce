<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\Fulfillment;
use AIArmada\AffiliateNetwork\Data\FulfillmentReceipt;
use AIArmada\AffiliateNetwork\Data\FulfillmentResult;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkLegSnapshot;
use AIArmada\AffiliateNetwork\Data\OfferDiscoveryFilter;
use AIArmada\AffiliateNetwork\Data\RestrictionContext;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Events\ConversionLocked;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Exceptions\RestrictionViolatedException;
use AIArmada\AffiliateNetwork\Features\Attribution\Api\AttributionApi;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCategory;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\EvaluateOfferRestrictions;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\OfferDiscoveryQuery;
use AIArmada\AffiliateNetwork\Features\Catalog\Queries\OfferMetricsQuery;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\CheckOfferCaps;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\FulfillConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\LockMaturedLegs;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\VoidMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\CreatorCommercialSummaryQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\CommerceSupport\Contracts\ExchangeRateProvider;
use AIArmada\CommerceSupport\Support\CurrencyConverter;
use AIArmada\Links\Models\Link;
use AIArmada\Links\Models\LinkClick;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function powerAffiliate(): Affiliate
{
    return Affiliate::create([
        'code' => 'PWR' . uniqid(),
        'handle' => 'power-' . uniqid(),
        'name' => 'Power Affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
}

function powerOffer(array $attributes = []): AffiliateOffer
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'power-' . uniqid() . '.example']);

    return AffiliateOffer::factory()->published()->forSite($site)->create(array_merge([
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
        'requires_approval' => false,
        'network_fee_bp' => null,
    ], $attributes));
}

function powerRecordedClicks(AffiliateOfferLink $link, int $count, ?CarbonImmutable $at = null, bool $isBot = false): void
{
    $tracked = Link::query()->withoutOwnerScope()->findOrFail($link->link_id);

    for ($index = 0; $index < $count; $index++) {
        LinkClick::create([
            'link_id' => $tracked->id,
            'subject_type' => $tracked->subject_type,
            'subject_id' => $tracked->subject_id,
            'occurred_at' => $at ?? CarbonImmutable::now(),
            'is_bot' => $isBot,
        ]);
    }
}

function powerPost(AffiliateOffer $offer, Affiliate $affiliate, string $reference, int $revenue = 10000, array $extra = []): NetworkConversionLeg
{
    return app(PostConversionLeg::class)->execute(
        offerId: (string) $offer->getKey(),
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: $revenue,
        currency: 'MYR',
        externalReference: $reference,
        externalCommission: externalNetworkCommission((string) $offer->getKey(), $reference, $extra['commission_minor'] ?? (int) round($revenue / 10), 'MYR', $extra['event_type'] ?? 'purchase'),
        linkId: $extra['link_id'] ?? null,
        linkCode: $extra['link_code'] ?? null,
        couponCode: $extra['coupon_code'] ?? null,
        eventType: $extra['event_type'] ?? 'purchase',
        status: $extra['status'] ?? LegStatus::Posted,
    );
}

describe('power feature: validation and locking window', function (): void {
    test('a pending leg locks after maturity, auto-fulfills and emits ConversionLocked', function (): void {
        Event::fake([ConversionLocked::class]);

        $offer = powerOffer(['locking_days' => 7]);
        $affiliate = powerAffiliate();
        $leg = powerPost($offer, $affiliate, 'LOCK-1', 50000);

        expect($leg->status)->toBe(LegStatus::Pending)
            ->and($leg->locks_at)->not->toBeNull();

        $locked = CarbonImmutable::withTestNow(CarbonImmutable::now()->addDays(8), fn (): array => app(LockMaturedLegs::class)->execute());

        $fresh = $leg->fresh();

        expect($locked)->toContain((string) $leg->getKey())
            ->and($fresh->status)->toBe(LegStatus::Posted)
            ->and($fresh->locked_at)->not->toBeNull();

        Event::assertDispatched(ConversionLocked::class);
    });

    test('future maturity cutoffs cannot post or fulfill pending legs', function (): void {
        $leg = powerPost(powerOffer(['locking_days' => 7]), powerAffiliate(), 'LOCK-FUTURE');

        expect(fn () => app(LockMaturedLegs::class)->execute(CarbonImmutable::now()->addDays(8)))
            ->toThrow(InvalidArgumentException::class, 'Maturity cutoff cannot be in the future.')
            ->and($leg->fresh()->status)->toBe(LegStatus::Pending)
            ->and($leg->fresh()->fulfilled_at)->toBeNull();
    });

    test('maturity is rechecked after selecting candidate legs', function (): void {
        $leg = powerPost(powerOffer(['locking_days' => 7]), powerAffiliate(), 'LOCK-RECHECK');
        $asOf = CarbonImmutable::now()->addDays(8);
        $rescheduled = false;

        Event::listen(QueryExecuted::class, function (QueryExecuted $event) use ($leg, $asOf, &$rescheduled): void {
            if ($rescheduled || ! str_starts_with($event->sql, 'select') || ! str_contains($event->sql, $leg->getTable()) || ! str_contains($event->sql, 'locks_at')) {
                return;
            }

            $rescheduled = true;

            NetworkConversionLeg::query()->whereKey($leg->getKey())->update(['locks_at' => $asOf->addDay()]);
        });

        expect(CarbonImmutable::withTestNow($asOf, fn (): array => app(LockMaturedLegs::class)->execute($asOf)))->not->toContain((string) $leg->getKey())
            ->and($rescheduled)->toBeTrue()
            ->and($leg->fresh()->status)->toBe(LegStatus::Pending)
            ->and($leg->fresh()->fulfilled_at)->toBeNull();
    });

    test('the lock-matured-legs command locks matured legs', function (): void {
        $offer = powerOffer(['locking_days' => 3]);
        $leg = powerPost($offer, powerAffiliate(), 'LOCK-CMD', 20000);

        CarbonImmutable::withTestNow(CarbonImmutable::now()->addDays(5), function (): void {
            $this->artisan('affiliate-network:lock-matured', [
                '--as-of' => CarbonImmutable::now()->toIso8601String(),
            ])->assertSuccessful();
        });

        expect($leg->fresh()->status)->toBe(LegStatus::Posted);
    });

    test('a fulfillment failure rolls back the lock without blocking other legs and rerun recovers it', function (): void {
        $offer = powerOffer(['locking_days' => 7]);
        AffiliateSite::query()->whereKey($offer->site_id)->update(['prepaid_balance_minor' => 100000, 'budget_currency' => 'MYR']);
        $affiliate = powerAffiliate();
        $failing = powerPost($offer, $affiliate, 'LOCK-RECOVER-FAIL', 10000);
        $healthy = powerPost($offer, $affiliate, 'LOCK-RECOVER-OK', 10000);
        $asOf = CarbonImmutable::now()->addDays(8);

        $failReferences = ['LOCK-RECOVER-FAIL'];
        $fulfillment = Mockery::mock(Fulfillment::class);
        $fulfillment->shouldReceive('fulfillsAutomatically')->andReturnTrue();
        $fulfillment->shouldReceive('fulfill')->andReturnUsing(function (NetworkLegSnapshot $leg) use (&$failReferences): FulfillmentResult {
            if (in_array($leg->externalReference, $failReferences, true)) {
                throw new RuntimeException('Fulfillment interrupted');
            }

            return new FulfillmentResult(receipt: new FulfillmentReceipt($leg->id, $leg->payoutOperator->value, 'fulfilled-reference', CarbonImmutable::now()));
        });
        app()->instance(Fulfillment::class, $fulfillment);

        expect(fn () => CarbonImmutable::withTestNow($asOf, fn (): array => app(LockMaturedLegs::class)->execute($asOf)))
            ->toThrow(RuntimeException::class, 'Maturity locking failed for 1 leg(s)')
            ->and($failing->fresh()->status)->toBe(LegStatus::Pending)
            ->and($failing->fresh()->fulfilled_at)->toBeNull()
            ->and($healthy->fresh()->status)->toBe(LegStatus::Posted)
            ->and($healthy->fresh()->fulfilled_at)->not->toBeNull();

        $failReferences = [];

        $locked = CarbonImmutable::withTestNow($asOf, fn (): array => app(LockMaturedLegs::class)->execute($asOf));

        expect($locked)->toContain((string) $failing->getKey())
            ->and($failing->fresh()->status)->toBe(LegStatus::Posted)
            ->and($failing->fresh()->fulfilled_at)->not->toBeNull();
    });

    test('creator commercial outcomes distinguish pending, unfulfilled, recorded fulfillment and reversals', function (): void {
        $affiliate = powerAffiliate();

        $pendingOffer = powerOffer(['locking_days' => 5]);
        $pending = powerPost($pendingOffer, $affiliate, 'BAL-PENDING', 10000);

        $posted = powerPost(powerOffer(), $affiliate, 'BAL-POSTED', 10000);
        app(FulfillConversionLeg::class)->execute((string) $posted->getKey());

        $reverseTarget = powerPost(powerOffer(), $affiliate, 'BAL-REVERSE', 30000);
        app(FulfillConversionLeg::class)->execute((string) $reverseTarget->getKey());
        app(ReverseConversionLeg::class)->execute((string) $reverseTarget->getKey(), 'refund');

        $balances = app(CreatorCommercialSummaryQuery::class)->for((string) $affiliate->getKey())['MYR'];

        expect($pending->fresh()->status)->toBe(LegStatus::Pending)
            ->and($balances->pendingMinor)->toBe($pending->payout_minor)
            ->and($balances->recordedFulfillmentMinor)->toBe($posted->payout_minor)
            ->and($balances->reversedMinor)->toBe(0)
            ->and($balances->postFulfillmentReversalMinor)->toBe(-$reverseTarget->payout_minor);
    });
});

describe('power feature: merchant billing and statements', function (): void {
    test('statement lifecycle generates, issues, pays and voids', function (): void {
        $offer = powerOffer();
        $leg = powerPost($offer, powerAffiliate(), 'STMT-1', 50000);
        $site = $offer->site;

        $statement = app(GenerateMerchantStatement::class)->execute(
            (string) $site->getKey(),
            'MYR',
            CarbonImmutable::now()->subDay()->startOfDay(),
            CarbonImmutable::now()->addDay()->endOfDay(),
        );

        expect($statement->status)->toBe(SettlementStatus::Draft)
            ->and($statement->leg_count)->toBe(1)
            ->and($leg->fresh()->statement_id)->toBe($statement->getKey());

        expect(fn () => app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE-1'))
            ->toThrow(InvalidArgumentException::class, 'Only issued statements');

        $issued = app(IssueMerchantStatement::class)->execute((string) $statement->getKey());
        expect($issued->status)->toBe(SettlementStatus::Issued)
            ->and($issued->due_at)->not->toBeNull();

        expect(fn () => app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), '  '))
            ->toThrow(InvalidArgumentException::class, 'nonempty payment reference');

        $paid = app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE-1');
        expect($paid->status)->toBe(SettlementStatus::Paid)
            ->and($paid->payments()->sole()->reference)->toBe('WIRE-1');

        expect(app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE-1')->paid_at->equalTo($paid->paid_at))->toBeTrue()
            ->and(fn () => app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE-2'))
            ->toThrow(InvalidArgumentException::class, 'conflicts');

        $second = powerPost($offer, powerAffiliate(), 'STMT-2', 10000);
        $voidable = app(GenerateMerchantStatement::class)->execute(
            (string) $site->getKey(),
            'MYR',
            CarbonImmutable::now()->subDay()->startOfDay(),
            CarbonImmutable::now()->addDay()->endOfDay(),
        );
        app(VoidMerchantStatement::class)->execute((string) $voidable->getKey());

        expect($voidable->fresh()->status)->toBe(SettlementStatus::Void)
            ->and($second->fresh()->statement_id)->toBeNull();
    });

    test('pay-when-paid gate blocks fulfilment until the statement is paid', function (): void {
        $offer = powerOffer();
        $site = $offer->site;
        $site->update(['require_settled_for_payout' => true]);

        $leg = powerPost($offer, powerAffiliate(), 'PWP-1', 40000);

        $statement = app(GenerateMerchantStatement::class)->execute(
            (string) $site->getKey(),
            'MYR',
            CarbonImmutable::now()->subDay()->startOfDay(),
            CarbonImmutable::now()->addDay()->endOfDay(),
        );

        expect(fn () => app(FulfillConversionLeg::class)->execute((string) $leg->getKey()))
            ->toThrow(RuntimeException::class, 'Pay-when-paid');

        app(IssueMerchantStatement::class)->execute((string) $statement->getKey());
        app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'WIRE-HOLD');

        $fulfilled = app(FulfillConversionLeg::class)->execute((string) $leg->getKey());

        expect($fulfilled->fulfilled_at)->not->toBeNull();
    });

    test('prepaid balance is deducted on conversion and refunded on reversal', function (): void {
        $offer = powerOffer();
        $site = $offer->site;
        $site->update(['prepaid_balance_minor' => 100000]);

        $leg = powerPost($offer, powerAffiliate(), 'PREPAID-1', 50000);

        $afterConversion = (int) $site->fresh()->prepaid_balance_minor;
        expect($afterConversion)->toBe(100000 - $leg->commission_minor);

        app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'refund');

        expect((int) $site->fresh()->prepaid_balance_minor)->toBe(100000);
    });

    test('monthly spend cap is enforced', function (): void {
        $offer = powerOffer();
        $site = $offer->site;
        $site->update(['monthly_spend_cap_minor' => 1000]);

        $first = powerPost($offer, powerAffiliate(), 'CAP-1', 10000);

        expect($first->commission_minor)->toBe(1000);

        expect(fn () => powerPost($offer, powerAffiliate(), 'CAP-2', 10000))
            ->toThrow(CapExceededException::class);
    });
});

describe('power feature: offer caps and smart fallback', function (): void {
    test('daily total and per-affiliate conversion caps stop new legs', function (string $capColumn): void {
        $offer = powerOffer([$capColumn => 1]);
        $affiliate = powerAffiliate();

        powerPost($offer, $affiliate, 'OFCAP-1', 10000);

        expect(app(CheckOfferCaps::class)->checkReason((string) $offer->getKey(), (string) $affiliate->getKey(), 0))
            ->toContain('cap');
    })->with(['daily_conversion_cap', 'total_conversion_cap', 'per_affiliate_conversion_cap']);

    test('monthly and total payout caps stop new legs', function (string $capColumn): void {
        $offer = powerOffer([$capColumn => 10000, 'network_fee_bp' => 0]);
        $affiliate = powerAffiliate();

        expect(fn () => powerPost($offer, $affiliate, 'PAYCAP-OVER', 100010))
            ->toThrow(CapExceededException::class);

        powerPost($offer, $affiliate, 'PAYCAP-1', 100000);

        expect(app(CheckOfferCaps::class)->checkReason((string) $offer->getKey()))->toContain('cap');
    })->with(['monthly_payout_cap_minor', 'total_payout_cap_minor']);

    test('prepaid balance blocks a payout that exceeds the remaining balance', function (): void {
        $offer = powerOffer();
        $site = $offer->site;
        $site->update(['prepaid_balance_minor' => 500]);

        expect(app(CheckOfferCaps::class)->checkReason((string) $offer->getKey(), null, 1000))
            ->toBe('site_prepaid_balance');
    });
});

describe('power feature: partial refund and multi-event CPA', function (): void {
    test('adjusting a leg posts an idempotent companion and updates counters', function (): void {
        $offer = powerOffer();
        $affiliate = powerAffiliate();
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->create();
        $leg = powerPost($offer, $affiliate, 'ADJ-1', 100000, ['link_id' => (string) $link->getKey(), 'link_code' => $link->link->slug]);

        expect(fn () => app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'NO-EVIDENCE', -50000, 'partial refund'))->toThrow(InvalidArgumentException::class);

        $adjustment = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'ADJ-REF-1', -50000, 'partial refund', newCommissionMinor: 5000, commissionEvidenceReference: 'EVID-ADJ-REF-1');

        expect($adjustment->revenue_minor)->toBe(-50000)
            ->and($adjustment->commission_minor)->toBe(-5000)
            ->and($adjustment->parent_leg_id)->toBe((string) $leg->getKey());

        $again = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'ADJ-REF-1', -50000, 'retry', newCommissionMinor: 5000, commissionEvidenceReference: 'EVID-ADJ-REF-1');

        expect($again->getKey())->toBe($adjustment->getKey())
            ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(1);
    });

    test('adjustments reserve additional funding without consuming a second conversion slot', function (): void {
        $offer = powerOffer(['total_conversion_cap' => 1, 'total_payout_cap_minor' => 2000, 'network_fee_bp' => 0]);
        $site = $offer->site;
        $site->update(['prepaid_balance_minor' => 1800]);
        $leg = powerPost($offer, powerAffiliate(), 'FUNDED-ADJ', 10000);
        $action = app(AdjustConversionLeg::class);

        $first = $action->execute((string) $leg->getKey(), 'UP-1', 5000, 'price correction', newCommissionMinor: 1500, commissionEvidenceReference: 'EVID-UP-1');
        expect($first->commission_minor)->toBe(500)
            ->and($site->fresh()->prepaid_balance_minor)->toBe(300);

        expect(fn () => $action->execute((string) $leg->getKey(), 'UP-2', 4000, 'price correction', newCommissionMinor: 1900, commissionEvidenceReference: 'EVID-UP-2'))
            ->toThrow(CapExceededException::class)
            ->and($site->fresh()->prepaid_balance_minor)->toBe(300)
            ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(1);

        $site->update(['prepaid_balance_minor' => 1000]);
        expect(fn () => $action->execute((string) $leg->getKey(), 'UP-3', 6000, 'price correction', newCommissionMinor: 2100, commissionEvidenceReference: 'EVID-UP-3'))
            ->toThrow(CapExceededException::class)
            ->and($site->fresh()->prepaid_balance_minor)->toBe(1000)
            ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(1);

        $refund = $action->execute((string) $leg->getKey(), 'DOWN-1', -5000, 'refund', newCommissionMinor: 1000, commissionEvidenceReference: 'EVID-DOWN-1');
        expect($refund->commission_minor)->toBe(-500)
            ->and($site->fresh()->prepaid_balance_minor)->toBe(1500);
    });

    test('distinct events on one reference earn separate multi-event CPA', function (): void {
        $offer = powerOffer([
            'rate_base_bp' => null,
            'event_rates' => [
                'purchase' => ['rate_fixed_minor' => 1000],
                'subscription' => ['rate_fixed_minor' => 250],
            ],
        ]);
        $affiliate = powerAffiliate();

        $purchase = powerPost($offer, $affiliate, 'MULTI-1', 0, ['event_type' => 'purchase', 'commission_minor' => 1000]);
        $subscription = powerPost($offer, $affiliate, 'MULTI-1', 0, ['event_type' => 'subscription', 'commission_minor' => 250]);

        expect($purchase->getKey())->not->toBe($subscription->getKey())
            ->and($purchase->commission_minor)->toBe(1000)
            ->and($subscription->commission_minor)->toBe(250);
    });
});

describe('power feature: marketplace discovery and metrics', function (): void {
    test('discovery filters by category subtree, currency, rate and featured', function (): void {
        $parent = AffiliateOfferCategory::factory()->create();
        $child = AffiliateOfferCategory::factory()->forParent($parent)->create();

        $inCategory = powerOffer(['category_id' => $child->getKey(), 'is_featured' => true, 'rate_base_bp' => 2500, 'currency' => 'MYR']);
        $other = powerOffer(['rate_base_bp' => 500, 'currency' => 'USD']);

        $query = app(OfferDiscoveryQuery::class);

        $byCategory = array_map(fn ($offer): string => $offer->id, $query->execute(new OfferDiscoveryFilter(categoryId: (string) $parent->getKey()))->offers);
        $byCurrency = array_map(fn ($offer): string => $offer->id, $query->execute(new OfferDiscoveryFilter(currency: 'USD'))->offers);
        $byRate = array_map(fn ($offer): string => $offer->id, $query->execute(new OfferDiscoveryFilter(minRateBp: 2000))->offers);
        $byFeatured = array_map(fn ($offer): string => $offer->id, $query->execute(new OfferDiscoveryFilter(featured: true))->offers);

        expect($byCategory)->toContain($inCategory->getKey())
            ->and($byCurrency)->toContain($other->getKey())
            ->and($byRate)->toContain($inCategory->getKey())
            ->and($byFeatured)->toContain($inCategory->getKey());
    });

    test('discovery applies restriction filtering', function (): void {
        $offer = powerOffer(['restrictions' => ['blocked_countries' => ['US']]]);
        $query = app(OfferDiscoveryQuery::class);

        $allowed = array_map(fn ($o): string => $o->id, $query->execute(new OfferDiscoveryFilter(country: 'MY'))->offers);
        $blocked = array_map(fn ($o): string => $o->id, $query->execute(new OfferDiscoveryFilter(country: 'US'))->offers);

        expect($allowed)->toContain($offer->getKey())
            ->and($blocked)->not->toContain($offer->getKey());
    });

    test('offer metrics compute epc, conversion and reversal rates', function (): void {
        $offer = powerOffer();
        $affiliate = powerAffiliate();
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->withStats(10, 0, 0)->create();
        powerRecordedClicks($link, 10);

        powerPost($offer, $affiliate, 'METRIC-1', 10000, ['link_id' => (string) $link->getKey(), 'link_code' => $link->link->slug]);
        $reversed = powerPost($offer, $affiliate, 'METRIC-2', 10000, ['link_id' => (string) $link->getKey(), 'link_code' => $link->link->slug]);
        app(ReverseConversionLeg::class)->execute((string) $reversed->getKey(), 'refund');

        $metrics = app(OfferMetricsQuery::class)->forOffer($offer->toRecord());

        expect($metrics->clicks)->toBe(10)
            ->and($metrics->conversions)->toBeGreaterThanOrEqual(1)
            ->and($metrics->reversalRate)->toBeGreaterThan(0.0)
            ->and($metrics->epcMinor)->toBeGreaterThan(0.0);
    });

    test('offer metrics report windowed revenue in the offer currency only', function (): void {
        $offer = powerOffer();
        $affiliate = powerAffiliate();
        AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->withStats(10, 1, 999999)->create();

        NetworkConversionLeg::factory()->forOffer($offer)->create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'status' => LegStatus::Posted,
            'revenue_minor' => 1000,
            'revenue_currency' => 'MYR',
            'commission_minor' => 100,
            'commission_currency' => 'MYR',
            'fee_minor' => 0,
            'payout_minor' => 100,
            'external_reference' => 'METRIC-CUR-MYR',
            'occurred_at' => CarbonImmutable::now()->subDay(),
        ]);

        NetworkConversionLeg::factory()->forOffer($offer)->create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'status' => LegStatus::Posted,
            'revenue_minor' => 7000,
            'revenue_currency' => 'USD',
            'commission_minor' => 700,
            'commission_currency' => 'USD',
            'fee_minor' => 0,
            'payout_minor' => 700,
            'external_reference' => 'METRIC-CUR-USD',
            'occurred_at' => CarbonImmutable::now()->subDay(),
        ]);

        NetworkConversionLeg::factory()->forOffer($offer)->create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'status' => LegStatus::Posted,
            'revenue_minor' => 5000,
            'revenue_currency' => 'MYR',
            'commission_minor' => 500,
            'commission_currency' => 'MYR',
            'fee_minor' => 0,
            'payout_minor' => 500,
            'external_reference' => 'METRIC-CUR-OLD',
            'occurred_at' => CarbonImmutable::now()->subDays(60),
        ]);

        $metrics = app(OfferMetricsQuery::class)->forOffer($offer->toRecord());

        expect($metrics->revenueMinor)->toBe(1000)
            ->and($metrics->payoutMinor)->toBe(100)
            ->and($metrics->conversions)->toBe(2)
            ->and($metrics->currency)->toBe('MYR');
    });

    test('offer metrics count only timestamped human clicks inside the window', function (): void {
        $offer = powerOffer();
        $affiliate = powerAffiliate();
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->withStats(999, 0, 0)->create();

        powerRecordedClicks($link, 3);
        powerRecordedClicks($link, 2, CarbonImmutable::now()->subDays(60));
        powerRecordedClicks($link, 1, null, true);

        NetworkConversionLeg::factory()->forOffer($offer)->create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'status' => LegStatus::Posted,
            'revenue_minor' => 1000,
            'revenue_currency' => 'MYR',
            'commission_minor' => 200,
            'commission_currency' => 'MYR',
            'fee_minor' => 0,
            'payout_minor' => 200,
            'external_reference' => 'METRIC-CLICKS',
            'occurred_at' => CarbonImmutable::now(),
        ]);

        $metrics = app(OfferMetricsQuery::class)->forOffer($offer->toRecord());

        expect($metrics->clicks)->toBe(3)
            ->and($metrics->conversions)->toBe(1)
            ->and($metrics->conversionRate)->toEqual(0.3333)
            ->and($metrics->epcMinor)->toEqual(66.67);
    });

    test('offer metrics count managed canonical link clicks by tracked subject identity', function (): void {
        $offer = powerOffer();
        $affiliate = powerAffiliate();
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->withStats(0, 0, 0)->create();

        $canonicalId = (string) Str::uuid();
        $tracked = Link::query()->withoutOwnerScope()->findOrFail($link->link_id);
        $tracked->forceFill(['subject_type' => 'managed-tracking-link', 'subject_id' => $canonicalId])->save();
        $link->forceFill(['canonical_tracking_link_id' => $canonicalId])->save();

        for ($index = 0; $index < 2; $index++) {
            LinkClick::create([
                'link_id' => $tracked->id,
                'subject_type' => 'managed-tracking-link',
                'subject_id' => $canonicalId,
                'occurred_at' => CarbonImmutable::now(),
                'is_bot' => false,
            ]);
        }

        LinkClick::create([
            'link_id' => $tracked->id,
            'subject_type' => 'bogus-subject',
            'subject_id' => $canonicalId,
            'occurred_at' => CarbonImmutable::now(),
            'is_bot' => false,
        ]);

        LinkClick::create([
            'link_id' => $tracked->id,
            'subject_type' => 'managed-tracking-link',
            'subject_id' => (string) Str::uuid(),
            'occurred_at' => CarbonImmutable::now(),
            'is_bot' => false,
        ]);

        $metrics = app(OfferMetricsQuery::class)->forOffer($offer->toRecord());

        expect($metrics->clicks)->toBe(2);
    });

    test('offer metrics epc ranking converts payout in every currency', function (): void {
        $offer = powerOffer();
        $affiliate = powerAffiliate();
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->withStats(0, 0, 0)->create();
        powerRecordedClicks($link, 10);

        foreach ([['MYR', 1000, 'EPC-MYR'], ['USD', 10000, 'EPC-USD'], ['SGD', 5000, 'EPC-SGD']] as [$currency, $payoutMinor, $reference]) {
            NetworkConversionLeg::factory()->forOffer($offer)->create([
                'affiliate_id' => (string) $affiliate->getKey(),
                'status' => LegStatus::Posted,
                'revenue_minor' => $payoutMinor * 10,
                'revenue_currency' => $currency,
                'commission_minor' => $payoutMinor,
                'commission_currency' => $currency,
                'fee_minor' => 0,
                'payout_minor' => $payoutMinor,
                'external_reference' => $reference,
                'occurred_at' => CarbonImmutable::now(),
            ]);
        }

        $converter = new CurrencyConverter(new class implements ExchangeRateProvider
        {
            public function baseCurrency(): string
            {
                return 'MYR';
            }

            public function rate(string $from, string $to, ?DateTimeInterface $asOf = null): ?float
            {
                return $from === 'USD' && $to === 'MYR' ? 4.0 : null;
            }
        });

        $query = new OfferMetricsQuery(
            app(AttributionApi::class),
            app(LedgerApi::class),
            app(EnrollmentApi::class),
            $converter,
        );

        $scores = $query->rankingScores([$offer->toRecord()], 'epc', CarbonImmutable::now()->subDays(30));

        expect($scores[$offer->id] ?? null)->toBe(4100.0);
    });
});

describe('power feature: restrictions and promotions enforcement', function (): void {
    test('does not reject conversion posting solely for an unspecified country', function (): void {
        $offer = powerOffer(['restrictions' => ['blocked_countries' => ['US']]]);

        expect(fn () => app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) powerAffiliate()->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'RESTRICT-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'RESTRICT-1', 1000, 'MYR'),
        ))->not->toThrow(RestrictionViolatedException::class);
    });

    test('an active bonus rate promotion lifts the commission', function (): void {
        $offer = powerOffer([
            'rate_base_bp' => 1000,
            'active_promotions' => [[
                'id' => 'bonus-1',
                'bonus_rate_bp' => 500,
                'starts_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
                'ends_at' => CarbonImmutable::now()->addDay()->toIso8601String(),
            ]],
        ]);

        $leg = powerPost($offer, powerAffiliate(), 'PROMO-1', 10000, ['commission_minor' => 1300]);

        expect($leg->commission_minor)->toBe(1300)
            ->and($leg->metadata)->not->toHaveKey('applied_promotion_id');
    });

    test('the catalog restriction evaluator flags a channel violation', function (): void {
        $offer = powerOffer(['restrictions' => ['blocked_channels' => ['email']]]);

        $evaluator = app(EvaluateOfferRestrictions::class);

        expect($evaluator->evaluate($offer->toRecord(), new RestrictionContext(channel: 'email')))->toBe('channel_restricted')
            ->and($evaluator->evaluate($offer->toRecord(), new RestrictionContext(channel: 'social')))->toBeNull();
    });
});

test('discovery fills pages beyond the old candidate cap and treats wildcard input literally', function (): void {
    $site = AffiliateSite::factory()->verified()->create();
    AffiliateOffer::factory()->count(12)->published()->forSite($site)->create([
        'is_featured' => true,
        'restrictions' => ['blocked_countries' => ['MY']],
    ]);
    $first = AffiliateOffer::factory()->published()->forSite($site)->create([
        'name' => 'Literal 50%_off',
        'is_featured' => false,
        'published_at' => now()->subDays(2),
    ]);
    $second = AffiliateOffer::factory()->published()->forSite($site)->create([
        'name' => 'Literal 50XXoff',
        'is_featured' => false,
        'published_at' => now()->subDays(3),
    ]);

    $query = app(OfferDiscoveryQuery::class);
    $page = $query->execute(new OfferDiscoveryFilter(country: 'MY', perPage: 1));
    expect(array_column($page->offers, 'id'))->toBe([$first->id])
        ->and($page->nextCursor)->not->toBeNull();

    $next = $query->execute(new OfferDiscoveryFilter(country: 'MY', perPage: 1, cursor: $page->nextCursor));
    expect(array_column($next->offers, 'id'))->toBe([$second->id])
        ->and($next->nextCursor)->toBeNull();

    $literal = $query->execute(new OfferDiscoveryFilter(search: '50%_off'));
    expect(array_column($literal->offers, 'id'))->toBe([$first->id]);
});

test('metric discovery ranks the complete eligible set and pages ties deterministically', function (): void {
    $site = AffiliateSite::factory()->verified()->create();
    $others = AffiliateOffer::factory()->count(12)->published()->forSite($site)->create(['is_featured' => true]);
    $leader = powerOffer(['is_featured' => false, 'published_at' => now()->subDays(2)]);
    $affiliate = powerAffiliate();
    $link = AffiliateOfferLink::factory()->forOffer($leader)->forAffiliateId((string) $affiliate->getKey())->withStats(10, 0, 0)->create();
    powerRecordedClicks($link, 10);
    powerPost($leader, $affiliate, 'DISCOVERY-LEADER', 10000, ['link_id' => (string) $link->getKey(), 'link_code' => $link->link->slug]);

    $query = app(OfferDiscoveryQuery::class);

    foreach (['epc', 'conversion_rate'] as $sort) {
        $page = $query->execute(new OfferDiscoveryFilter(sort: $sort, perPage: 2));
        $ids = array_column($page->offers, 'id');
        expect($ids[0])->toBe($leader->id);

        while ($page->nextCursor !== null) {
            $page = $query->execute(new OfferDiscoveryFilter(sort: $sort, perPage: 2, cursor: $page->nextCursor));
            $ids = [...$ids, ...array_column($page->offers, 'id')];
        }

        expect($ids)->toBe([$leader->id, ...$others->pluck('id')->sort()->values()->all()]);
    }
});
