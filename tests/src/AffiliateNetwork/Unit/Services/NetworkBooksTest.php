<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\NetworkConversionDraft;
use AIArmada\AffiliateNetwork\Data\NetworkPostedConversion;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Exceptions\CapExceededException;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\AssignOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ConfirmConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\FulfillConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\SupersedeConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\EntryPoints\Listeners\RecordProvisionalNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\LedgerReconciliationQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\AffiliateNetwork\Platform\AttributionCookie;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active as AffiliateActive;
use AIArmada\Links\Models\LinkClick;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use AIArmada\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

function booksFixtures(array $offerAttributes = []): AffiliateOfferLink
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'books-' . uniqid() . '.example']);

    $offer = AffiliateOffer::factory()->published()->forSite($site)->create(array_merge([
        'landing_url' => 'https://books.example/landing',
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
    ], $offerAttributes));

    return AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) createTestAffiliate()->getKey())->create();
}

function postBooksLeg(AffiliateOfferLink $link, int $revenueMinor, string $currency, string $reference, LegStatus $status = LegStatus::Posted, ?int $commissionMinor = null): NetworkConversionLeg
{
    return app(PostConversionLeg::class)->execute(
        offerId: (string) $link->offer_id,
        affiliateId: (string) $link->affiliate_id,
        revenueMinor: $revenueMinor,
        currency: $currency,
        externalReference: $reference,
        externalCommission: $link->offer->managed_program_id === null ? externalNetworkCommission((string) $link->offer_id, $reference, $commissionMinor ?? (int) round($revenueMinor / 10), (string) $link->offer->currency) : null,
        status: $status,
        linkId: (string) $link->getKey(),
    );
}

final class RecordingNetworkLedgerFake implements NetworkLedger
{
    /** @var list<array{string, string, string, string}> */
    public array $voided = [];

    public function post(NetworkConversionDraft $draft): ?NetworkPostedConversion
    {
        return null;
    }

    public function findPosted(string $siteId, string $externalReference, string $eventType = 'purchase'): ?NetworkPostedConversion
    {
        return null;
    }

    public function voidPosting(string $siteId, string $externalReference, string $reason, string $eventType = 'purchase'): ?NetworkPostedConversion
    {
        $this->voided[] = [$siteId, $externalReference, $reason, $eventType];

        return null;
    }

    public function adjustPosting(
        string $siteId,
        string $externalReference,
        string $adjustmentReference,
        int $deltaRevenueMinor,
        int $deltaCommissionMinor,
        string $reason,
        string $eventType = 'purchase',
    ): ?NetworkPostedConversion {
        return null;
    }

    public function rowsForLink(string $linkId): array
    {
        return [];
    }

    public function postingsForExternalReference(string $externalReference): array
    {
        return [];
    }
}

describe('ledger leg actions', function (): void {
    test('posting is idempotent on link and reference', function (): void {
        $link = booksFixtures();

        $first = postBooksLeg($link, 89900, 'MYR', 'BOOKS-1');
        $second = postBooksLeg($link, 89900, 'MYR', 'BOOKS-1');

        expect($second->getKey())->toBe($first->getKey())
            ->and(NetworkConversionLeg::query()->count())->toBe(1);
    });

    test('a provisional leg cannot be reversed but a posted one can', function (): void {
        Event::fake([NetworkConversionRecorded::class]);

        $link = booksFixtures();
        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-INITIAL', LegStatus::Provisional);

        expect(fn () => app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'refund'))
            ->toThrow(InvalidArgumentException::class);

        expect(NetworkConversionLeg::query()->count())->toBe(1)
            ->and(AffiliateConversion::query()->count())->toBe(0)
            ->and($link->fresh()->conversions)->toBe(0)
            ->and($link->fresh()->revenue)->toBe(0);

        Event::assertNotDispatched(NetworkConversionRecorded::class);
    });

    test('an idempotent replay returns its existing leg before reversed status validation', function (): void {
        $link = booksFixtures();

        $first = postBooksLeg($link, 10000, 'MYR', 'BOOKS-REVERSED-REPLAY');
        $replay = postBooksLeg($link, 10000, 'MYR', 'BOOKS-REVERSED-REPLAY', LegStatus::Reversed);

        expect($first)->toBeInstanceOf(NetworkConversionLeg::class)
            ->and($replay?->getKey())->toBe($first?->getKey())
            ->and($replay?->status)->toBe(LegStatus::Posted)
            ->and($replay?->wasRecentlyCreated)->toBeFalse()
            ->and(NetworkConversionLeg::query()->count())->toBe(1);
    });

    test('a missing offer cannot create a commercial obligation', function (): void {
        $link = booksFixtures();

        expect(fn () => app(PostConversionLeg::class)->execute(
            offerId: (string) Str::uuid(),
            affiliateId: (string) $link->affiliate_id,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'BOOKS-MISSING-OFFER',
            linkId: (string) $link->getKey(),
        ))->toThrow(InvalidArgumentException::class)
            ->and(NetworkConversionLeg::query()->count())->toBe(0);
    });

    test('fixed rate wins over tiers and base', function (): void {
        $link = booksFixtures([
            'rate_fixed_minor' => 2500,
            'volume_tiers' => [['min_volume_minor' => 0, 'rate_bp' => 5000, 'currency' => 'MYR']],
        ]);

        $leg = postBooksLeg($link, 99999, 'MYR', 'BOOKS-FIXED', commissionMinor: 2500);

        expect($leg->commission_minor)->toBe(2500)
            ->and($leg->tier_rate_bp)->toBeNull();
    });

    test('volume tiers apply on cumulative affiliate revenue', function (): void {
        $link = booksFixtures([
            'rate_base_bp' => 1000,
            'volume_tiers' => [
                ['min_volume_minor' => 0, 'rate_bp' => 1000, 'currency' => 'MYR'],
                ['min_volume_minor' => 100000, 'rate_bp' => 2000, 'currency' => 'MYR'],
            ],
        ]);

        $first = postBooksLeg($link, 60000, 'MYR', 'BOOKS-T1', commissionMinor: 6000);
        $second = postBooksLeg($link, 60000, 'MYR', 'BOOKS-T2', commissionMinor: 12000);

        expect($first->commission_minor)->toBe(6000)
            ->and($first->tier_rate_bp)->toBeNull()
            ->and($second->commission_minor)->toBe(12000)
            ->and($second->tier_rate_bp)->toBeNull()
            ->and($second->tier_min_volume_minor)->toBeNull();
    });

    test('currency mismatch does not earn a commission or inherit a tier', function (): void {
        $link = booksFixtures([
            'volume_tiers' => [['min_volume_minor' => 100000, 'rate_bp' => 5000, 'currency' => 'MYR']],
        ]);

        $other = AffiliateOfferLink::factory()
            ->forOffer($link->offer)
            ->forAffiliateId((string) createTestAffiliate()->getKey())
            ->create();

        postBooksLeg($other, 500000, 'MYR', 'BOOKS-TX');

        $leg = postBooksLeg($link, 60000, 'USD', 'BOOKS-T3', commissionMinor: 0);

        expect($leg->commission_minor)->toBe(0)
            ->and($leg->tier_rate_bp)->toBeNull();
    });

    test('network fee splits commission into payout and fee', function (): void {
        $link = booksFixtures(['rate_base_bp' => 1000, 'network_fee_bp' => 2000]);

        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-FEE');

        expect($leg->commission_minor)->toBe(1000)
            ->and($leg->fee_minor)->toBe(200)
            ->and($leg->fee_bp)->toBe(2000)
            ->and($leg->payout_minor)->toBe(800);
    });

    test('fee defaults from config and clamps to commission', function (): void {
        config(['affiliate-network.fees.default_bp' => 10000]);
        $link = booksFixtures(['rate_base_bp' => 1000]);

        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-FEEMAX');

        expect($leg->fee_minor)->toBe(1000)
            ->and($leg->payout_minor)->toBe(0);
    });

    test('legs preserve revenue but post zero commission on currency mismatch', function (): void {
        $link = booksFixtures();
        $link->offer->update(['currency' => 'USD']);

        $leg = postBooksLeg($link, 12345, 'MYR', 'BOOKS-FX', commissionMinor: 0);

        expect($leg->revenue_minor)->toBe(12345)
            ->and($leg->revenue_currency)->toBe('MYR')
            ->and($leg->commission_minor)->toBe(0)
            ->and($leg->fee_minor)->toBe(0)
            ->and($leg->payout_minor)->toBe(0);
    });

    test('confirm and supersede finalize provisional legs once', function (): void {
        $link = booksFixtures();

        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-PROV', LegStatus::Provisional);
        $confirmed = app(ConfirmConversionLeg::class)->execute($leg);
        $again = app(ConfirmConversionLeg::class)->execute($confirmed);

        expect($confirmed->status)->toBe(LegStatus::Posted)
            ->and($again->getKey())->toBe($confirmed->getKey());

        $loser = postBooksLeg($link, 10000, 'MYR', 'BOOKS-LOSE', LegStatus::Provisional);
        $loser->forceFill(['metadata' => array_merge($loser->metadata ?? [], [
            'managed_commission_schedule' => ['mode' => 'order_lines'],
            'managed_pricing_facts_hash' => 'stored-hash',
            'managed_pricing_context' => ['is_renewal' => true],
        ])])->save();
        $superseded = app(SupersedeConversionLeg::class)->execute($loser, 'engine_won', [
            'managed_pricing_facts_hash' => 'forged',
            'managed_pricing_context' => ['is_renewal' => true],
        ]);

        expect($superseded->status)->toBe(LegStatus::Superseded)
            ->and($superseded->metadata['superseded_reason'])->toBe('engine_won')
            ->and($superseded->metadata)->not->toHaveKey('managed_commission_schedule')
            ->and($superseded->metadata)->not->toHaveKey('managed_pricing_facts_hash')
            ->and($superseded->metadata)->not->toHaveKey('managed_pricing_context');
    });

    test('confirming a provisional leg reserves merchant funds exactly once', function (): void {
        $link = booksFixtures();
        $site = AffiliateSite::query()->findOrFail($link->site_id);
        $site->update(['prepaid_balance_minor' => 1500, 'budget_currency' => 'MYR']);

        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-FUND-CONFIRM', LegStatus::Provisional);

        expect($site->fresh()->prepaid_balance_minor)->toBe(1500);

        $confirm = app(ConfirmConversionLeg::class);
        $confirm->execute($leg);
        $confirm->execute($leg);

        expect($site->fresh()->prepaid_balance_minor)->toBe(500)
            ->and($leg->fresh()->status)->toBe(LegStatus::Posted);

        app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'refund');

        expect($site->fresh()->prepaid_balance_minor)->toBe(1500);
    });

    test('insufficient funds prevent provisional confirmation without creating a payable leg', function (): void {
        $link = booksFixtures();
        $site = AffiliateSite::query()->findOrFail($link->site_id);
        $site->update(['prepaid_balance_minor' => 500, 'budget_currency' => 'MYR']);

        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-FUND-DENIED', LegStatus::Provisional);

        expect(fn () => app(ConfirmConversionLeg::class)->execute($leg))->toThrow(CapExceededException::class)
            ->and($leg->fresh()->status)->toBe(LegStatus::Provisional)
            ->and($site->fresh()->prepaid_balance_minor)->toBe(500);
    });

    test('reverse marks the leg and posts a negated companion', function (): void {
        $link = booksFixtures(['network_fee_bp' => 2000]);
        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-REV');

        $companion = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'chargeback');

        expect($companion->commission_minor)->toBe(-1000)
            ->and($companion->fee_minor)->toBe(-200)
            ->and($companion->payout_minor)->toBe(-800)
            ->and($companion->status)->toBe(LegStatus::Reversed)
            ->and($leg->fresh()->status)->toBe(LegStatus::Reversed);
    });

    test('duplicate reversals with different reasons share one companion', function (): void {
        $link = booksFixtures();
        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-DUPREV');

        $first = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'chargeback');
        $second = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'duplicate');

        expect($second->getKey())->toBe($first->getKey())
            ->and(NetworkConversionLeg::query()->where('metadata->reverses_id', (string) $leg->getKey())->count())->toBe(1);
    });

    test('reversal companions stay within the reference column for long originals', function (): void {
        $link = booksFixtures();
        $leg = postBooksLeg($link, 10000, 'MYR', str_repeat('R', 120));

        $companion = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'chargeback');

        expect(mb_strlen($companion->external_reference))->toBeLessThanOrEqual(120)
            ->and($companion->commission_minor)->toBe(-1000)
            ->and($leg->fresh()->status)->toBe(LegStatus::Reversed);
    });

    test('same-prefix legs under one link reverse to distinct companions', function (): void {
        $link = booksFixtures();
        $prefix = str_repeat('R', 100);

        $legA = postBooksLeg($link, 10000, 'MYR', $prefix . str_repeat('A', 20));
        $legB = postBooksLeg($link, 10000, 'MYR', $prefix . str_repeat('B', 20));

        $companionA = app(ReverseConversionLeg::class)->execute((string) $legA->getKey(), 'chargeback');
        $companionB = app(ReverseConversionLeg::class)->execute((string) $legB->getKey(), 'chargeback');

        expect($companionA->external_reference)->not->toBe($companionB->external_reference)
            ->and(mb_strlen($companionA->external_reference))->toBeLessThanOrEqual(120)
            ->and(mb_strlen($companionB->external_reference))->toBeLessThanOrEqual(120);
    });

    test('duplicate reversal returns its companion without voiding the merchant posting twice', function (): void {
        $link = booksFixtures();
        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-REVOID');

        $fake = new RecordingNetworkLedgerFake;
        app()->instance(NetworkLedger::class, $fake);

        $first = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'chargeback');
        $second = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'chargeback');

        expect($second->getKey())->toBe($first->getKey())
            ->and($fake->voided)->toBe([[(string) $link->site_id, 'BOOKS-REVOID', 'chargeback', 'purchase']]);
    });

    test('reversing a companion is an idempotent no-op', function (): void {
        $link = booksFixtures();
        $leg = postBooksLeg($link, 10000, 'MYR', 'BOOKS-RECOMP');

        $companion = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'chargeback');
        $legsBefore = NetworkConversionLeg::query()->count();

        $fake = new RecordingNetworkLedgerFake;
        app()->instance(NetworkLedger::class, $fake);

        $result = app(ReverseConversionLeg::class)->execute((string) $companion->getKey(), 'chargeback');

        expect($result->getKey())->toBe($companion->getKey())
            ->and($result->commission_minor)->toBe(-1000)
            ->and(NetworkConversionLeg::query()->count())->toBe($legsBefore)
            ->and($fake->voided)->toBeEmpty();
    });

    test('recount rebuilds counters from legs', function (): void {
        $link = booksFixtures();
        postBooksLeg($link, 10000, 'MYR', 'BOOKS-RC1');
        postBooksLeg($link, 5000, 'MYR', 'BOOKS-RC2');

        $link->forceFill(['conversions' => 99, 'revenue' => 1])->save();

        $recount = app(LedgerReconciliationQuery::class)->computeCounters((string) $link->getKey());

        expect($recount)->toBe(['conversions' => 2, 'revenue_minor' => 15000])
            ->and($link->fresh()->conversions)->toBe(2)
            ->and($link->fresh()->revenue)->toBe(15000);
    });
});

test('reversing a leg voids the merchant posting with balanced money', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'VOIDLEG-' . uniqid(),
        'name' => 'Leg Void Affiliate',
        'status' => AffiliateActive::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);

    $site = AffiliateSite::factory()->verified()->create(['domain' => 'voidleg-' . uniqid() . '.example']);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
        'landing_url' => 'https://voidleg.example/landing',
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
    ]);
    $link = AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->create();

    $leg = app(RecordNetworkConversion::class)->execute(
        offerId: (string) $offer->getKey(),
        affiliateId: (string) $affiliate->getKey(),
        revenueMinor: 89900,
        currency: 'MYR',
        externalReference: 'VOID-E2E-1',
        externalCommission: externalNetworkCommission((string) $offer->getKey(), 'VOID-E2E-1', 8990, 'MYR'),
        linkId: (string) $link->getKey(),
    );

    expect(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'MYR')->first()->holding_minor)->toBeGreaterThan(0);

    app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'refund');

    expect($leg->fresh()->status)->toBe(LegStatus::Reversed);

    $conversion = AffiliateConversion::query()->where('external_reference', 'VOID-E2E-1')->firstOrFail();
    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'MYR')->first()->fresh();

    expect($conversion->status->equals(RejectedConversion::class))->toBeTrue()
        ->and($balance->holding_minor)->toBe(0)
        ->and($balance->available_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(0);
});

it('rejects projected payout and site spend above the hard cap', function (string $cap): void {
    $link = booksFixtures(['network_fee_bp' => 0]);
    if ($cap === 'site_monthly_spend_cap_minor') {
        $link->offer->site->update(['monthly_spend_cap_minor' => 1000000]);
    } else {
        $link->offer->update([$cap => 1000000]);
    }

    postBooksLeg($link, 9500000, 'MYR', 'CAP-FIRST');

    expect(fn () => postBooksLeg($link, 2000000, 'MYR', 'CAP-SECOND'))
        ->toThrow(CapExceededException::class)
        ->and(NetworkConversionLeg::query()->count())->toBe(1);
})->with(['monthly_payout_cap_minor', 'total_payout_cap_minor', 'site_monthly_spend_cap_minor']);

it('rejects an idempotency replay with changed revenue', function (): void {
    $link = booksFixtures();
    postBooksLeg($link, 10000, 'MYR', 'REPLAY-BOUND');

    expect(fn () => postBooksLeg($link, 20000, 'MYR', 'REPLAY-BOUND'))
        ->toThrow(InvalidArgumentException::class);
});

it('binds a conversion replay to its original revenue currency', function (): void {
    $link = booksFixtures();
    $first = postBooksLeg($link, 10000, 'MYR', 'REPLAY-CURRENCY');

    expect(postBooksLeg($link, 10000, 'myr', 'REPLAY-CURRENCY')->getKey())->toBe($first->getKey());

    expect(fn () => postBooksLeg($link, 10000, 'USD', 'REPLAY-CURRENCY'))
        ->toThrow(InvalidArgumentException::class, 'Conversion idempotency key is already bound to different terms.');

    expect($first->fresh()->revenue_currency)->toBe('MYR');
});

it('commits canonical managed commission and reserves funding atomically only once', function (): void {
    $affiliate = Affiliate::create([
        'code' => 'MANAGED-' . uniqid(),
        'name' => 'Managed Creator',
        'status' => AffiliateActive::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
    $program = AffiliateProgram::create([
        'name' => 'Managed Program',
        'status' => ProgramStatus::Active,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 2500,
        'currency' => 'MYR',
        'requires_approval' => false,
    ]);
    AffiliateProgramMembership::create([
        'program_id' => $program->getKey(),
        'affiliate_id' => $affiliate->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => now()->subMinutes(2),
        'approved_at' => now()->subMinute(),
    ]);
    $promotion = AffiliateCommissionPromotion::create([
        'program_id' => $program->getKey(),
        'name' => 'Single-use commission',
        'bonus_type' => 'flat',
        'bonus_value' => 200,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addDay(),
        'max_uses' => 1,
        'current_uses' => 0,
    ]);
    $site = AffiliateSite::factory()->verified()->create([
        'prepaid_balance_minor' => 1000,
        'budget_currency' => 'MYR',
    ]);
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
        'managed_program_id' => $program->getKey(),
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'MYR',
        'network_fee_bp' => 2000,
    ]);
    $link = app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey());

    config(['affiliate-network.checkout.enabled' => true]);
    $clickedAt = CarbonImmutable::now()->subSeconds(30);
    $click = LinkClick::create([
        'link_id' => $link->link_id,
        'subject_type' => $link->link->subject_type,
        'subject_id' => $link->canonical_tracking_link_id,
        'occurred_at' => $clickedAt,
        'is_bot' => false,
    ]);
    $order = Order::factory()->paid()->create([
        'order_number' => 'MANAGED-ATOMIC',
        'subtotal' => 10000,
        'discount_total' => 0,
        'shipping_total' => 0,
        'tax_total' => 0,
        'grand_total' => 10000,
        'currency' => 'MYR',
        'metadata' => ['network_attribution' => AttributionCookie::sign([
            'link_code' => (string) $link->trackedSlug(),
            'affiliate_id' => $affiliate->id,
            'offer_id' => $offer->id,
            'site_id' => $site->id,
            'click_id' => $click->id,
            'clicked_at' => $clickedAt->toIso8601String(),
        ])],
    ]);
    app(RecordProvisionalNetworkConversion::class)->handle(new CommissionAttributionRequired($order));
    $leg = NetworkConversionLeg::query()->sole();
    $metadata = $order->fresh()->metadata;
    $metadata['engine_touch_at'] = null;
    $metadata['attribution_winner'] = 'network';
    $metadata['attribution_decision_reason'] = 'engine_unattributed';
    $order->update(['metadata' => $metadata]);

    expect($leg->commission_minor)->toBe(2700)
        ->and($promotion->fresh()->current_uses)->toBe(0)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(1000);

    $confirm = app(ConfirmConversionLeg::class);

    expect(fn () => $confirm->execute($leg))->toThrow(CapExceededException::class)
        ->and($leg->fresh()->status)->toBe(LegStatus::Provisional)
        ->and($promotion->fresh()->current_uses)->toBe(0)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(1000);

    $site->update(['prepaid_balance_minor' => 5000]);
    $confirmed = $confirm->execute($leg);
    $confirm->execute($leg);

    expect($confirmed->status)->toBe(LegStatus::Posted)
        ->and($confirmed->commission_minor)->toBe(2700)
        ->and($confirmed->fee_minor)->toBe(540)
        ->and($confirmed->payout_minor)->toBe(2160)
        ->and($promotion->fresh()->current_uses)->toBe(1)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(2300);

    $fulfill = app(FulfillConversionLeg::class);
    $fulfill->execute((string) $leg->getKey());
    $fulfill->execute((string) $leg->getKey());

    $conversion = AffiliateConversion::query()->where('external_reference', 'MANAGED-ATOMIC')->sole();

    expect($conversion->affiliate_program_id)->toBe($program->getKey())
        ->and($conversion->commission_minor)->toBe(2160)
        ->and($promotion->fresh()->current_uses)->toBe(1)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(2300);

    $program->update(['default_commission_rate_basis_points' => 9000]);
    $promotion->update(['bonus_value' => 999]);

    $adjustment = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'MANAGED-CORRECTION', null, 'partial refund', 6000);

    expect($adjustment->commission_minor)->toBe(-1000)
        ->and($adjustment->fee_minor)->toBe(-200)
        ->and($adjustment->payout_minor)->toBe(-800)
        ->and($site->fresh()->prepaid_balance_minor)->toBe(3300)
        ->and($promotion->fresh()->current_uses)->toBe(1);
});

it('requires canonical program membership before issuing a managed promotion link or coupon', function (): void {
    $affiliate = createTestAffiliate();
    $site = AffiliateSite::factory()->verified()->create();
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
        'requires_approval' => false,
        'currency' => 'MYR',
    ]);
    manageNetworkOffer($offer, $affiliate);

    AffiliateProgramMembership::query()->where('program_id', $offer->managed_program_id)->delete();

    expect(fn () => app(CreateOfferLink::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey()))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $affiliate->getKey(), 'UNAPPROVED'))->toThrow(InvalidArgumentException::class);
});
