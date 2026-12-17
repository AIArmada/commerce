<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\MerchantCreditAuthorization;
use AIArmada\AffiliateNetwork\Contracts\MerchantPaymentVerifier;
use AIArmada\AffiliateNetwork\Contracts\NetworkLedger;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\MerchantStatementSummary;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Data\VerifiedMerchantPayment;
use AIArmada\AffiliateNetwork\Events\MerchantStatementIssued;
use AIArmada\AffiliateNetwork\Events\NetworkConversionRecorded;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\AssignOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\RecordLinkCounters;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AllocateMerchantCredit;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\FulfillConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordNetworkConversion;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\VoidMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\MerchantReceivables;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingMovement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantFundingReservation;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\LedgerReconciliationQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Actions\VoidAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReportingReader;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionSelection;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;

beforeEach(function (): void {
    $this->site = AffiliateSite::factory()->verified()->create(['domain' => 'bridge-example.com']);
    $this->offer = AffiliateOffer::factory()->published()->forSite($this->site)->create([
        'landing_url' => 'https://bridge-example.com/landing',
        'requires_approval' => false,
        'rate_base_bp' => 1000,
        'rate_fixed_minor' => null,
        'currency' => 'USD',
    ]);
    $this->affiliate = Affiliate::create([
        'code' => 'BRIDGE' . uniqid(),
        'name' => 'Bridge Test Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
    $this->link = AffiliateOfferLink::factory()
        ->forOffer($this->offer)
        ->forAffiliateId((string) $this->affiliate->getKey())
        ->create(['currency' => 'USD']);
});

function recordBridgeConversion(AffiliateOfferLink $link, int $revenueMinor, string $currency, string $reference, string $eventType = 'purchase', ?int $commissionMinor = null): NetworkConversionLeg
{
    return app(RecordNetworkConversion::class)->execute(
        offerId: (string) $link->offer_id,
        affiliateId: (string) $link->affiliate_id,
        revenueMinor: $revenueMinor,
        currency: $currency,
        externalReference: $reference,
        externalCommission: externalNetworkCommission((string) $link->offer_id, $reference, $commissionMinor ?? (int) round($revenueMinor / 10), (string) $link->offer->currency, $eventType),
        eventType: $eventType,
        linkId: (string) $link->getKey(),
    );
}

describe('network ledger bridge', function (): void {
    test('posts a book leg and fulfills the creator share into merchant books', function (): void {
        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ORDER-1');

        $leg = NetworkConversionLeg::query()->where('external_reference', 'BRIDGE-ORDER-1')->firstOrFail();
        $conversion = AffiliateConversion::query()
            ->where('origin', 'marketplace')
            ->where('source_ref', (string) $this->link->getKey())
            ->firstOrFail();

        expect($leg->commission_minor)->toBe(1000)
            ->and($leg->payout_minor)->toBe(1000)
            ->and($conversion->commission_minor)->toBe(1000)
            ->and($conversion->commission_currency)->toBe('USD')
            ->and($conversion->value_minor)->toBe(10000)
            ->and($conversion->external_reference)->toBe('BRIDGE-ORDER-1')
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->first()?->holding_minor)->toBe(1000);
    });

    test('fulfills the payout share when a network fee applies', function (): void {
        $this->offer->forceFill(['network_fee_bp' => 2000])->save();

        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ORDER-FEE');

        $leg = NetworkConversionLeg::query()->where('external_reference', 'BRIDGE-ORDER-FEE')->firstOrFail();
        $conversion = AffiliateConversion::query()
            ->where('origin', 'marketplace')
            ->where('external_reference', 'BRIDGE-ORDER-FEE')
            ->firstOrFail();

        expect($leg->commission_minor)->toBe(1000)
            ->and($leg->fee_minor)->toBe(200)
            ->and($leg->payout_minor)->toBe(800)
            ->and($conversion->commission_minor)->toBe(800)
            ->and($conversion->metadata['network_fee_minor'])->toBe(200);
    });

    test('posts fixed commissions from the offer terms', function (): void {
        $this->offer->forceFill(['rate_base_bp' => null, 'rate_fixed_minor' => 500])->save();

        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ORDER-2', commissionMinor: 500);

        $conversion = AffiliateConversion::query()
            ->where('origin', 'marketplace')
            ->where('source_ref', (string) $this->link->getKey())
            ->firstOrFail();

        expect($conversion->commission_minor)->toBe(500)
            ->and($conversion->commission_currency)->toBe('USD');
    });

    test('ledger posting is idempotent on the external reference', function (): void {
        Event::fake([NetworkConversionRecorded::class]);

        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ORDER-3');
        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ORDER-3');

        expect(AffiliateConversion::query()->where('source_ref', (string) $this->link->getKey())->count())->toBe(1)
            ->and(NetworkConversionLeg::query()->where('link_id', (string) $this->link->getKey())->count())->toBe(1)
            ->and($this->link->fresh()->conversions)->toBe(1);

        Event::assertDispatchedTimes(NetworkConversionRecorded::class, 1);
    });

    test('distinct event types on one order fulfill and reverse independently', function (): void {
        $signup = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-MULTI', 'signup');
        $purchase = recordBridgeConversion($this->link, 20000, 'USD', 'BRIDGE-MULTI');

        expect(AffiliateConversion::query()->where('external_reference', 'BRIDGE-MULTI')->count())->toBe(2);

        app(ReverseConversionLeg::class)->execute((string) $signup->getKey(), 'signup refund');

        expect($signup->fresh()->status)->toBe(LegStatus::Reversed)
            ->and($purchase->fresh()->status)->toBe(LegStatus::Posted)
            ->and(app(MerchantLedger::class)->findPosting('marketplace', (string) $this->site->getKey(), 'BRIDGE-MULTI', 'purchase')?->commissionMinor)->toBe(2000)
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->holding_minor)->toBe(2000);
    });

    test('coupon-only reversals isolate identical codes and references across merchant sites', function (): void {
        $otherSite = AffiliateSite::factory()->verified()->create(['domain' => 'other-bridge-example.com']);
        $otherOffer = AffiliateOffer::factory()->published()->forSite($otherSite)->create([
            'requires_approval' => false,
            'rate_base_bp' => 1000,
            'rate_fixed_minor' => null,
            'currency' => 'USD',
        ]);

        $record = function (AffiliateOffer $offer): NetworkConversionLeg {
            $coupon = app(AssignOfferCoupon::class)->execute((string) $offer->getKey(), (string) $this->affiliate->getKey(), 'SAVE10');

            return app(RecordNetworkConversion::class)->execute(
                offerId: (string) $offer->getKey(),
                affiliateId: (string) $this->affiliate->getKey(),
                revenueMinor: 10000,
                currency: 'USD',
                externalReference: 'SAME-ORDER',
                externalCommission: externalNetworkCommission((string) $offer->getKey(), 'SAME-ORDER', 1000, 'USD'),
                couponCode: $coupon->code,
            );
        };

        $first = $record($this->offer);
        $second = $record($otherOffer);
        $firstPosting = AffiliateConversion::query()->where('source_ref', 'coupon:' . $this->site->getKey() . ':SAVE10')->firstOrFail();
        $secondPosting = AffiliateConversion::query()->where('source_ref', 'coupon:' . $otherSite->getKey() . ':SAVE10')->firstOrFail();

        expect($firstPosting->getKey())->not->toBe($secondPosting->getKey());

        app(ReverseConversionLeg::class)->execute((string) $first->getKey(), 'network refund');

        expect($first->fresh()->status)->toBe(LegStatus::Reversed)
            ->and($firstPosting->fresh()->status->getValue())->toBe('rejected')
            ->and($second->fresh()->status)->toBe(LegStatus::Posted)
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->holding_minor)->toBe(1000);

        expect(fn () => app(VoidAffiliateConversion::class)->handle($secondPosting, 'merchant refund'))
            ->toThrow(InvalidArgumentException::class, 'Network reversal requires an accepted commercial correction.');

        app(ReverseConversionLeg::class)->execute((string) $second->getKey(), 'merchant refund');

        expect($second->fresh()->status)->toBe(LegStatus::Reversed)
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->holding_minor)->toBe(0);
    });

    test('external payout is not clamped by local commission configuration', function (): void {
        config(['affiliates.commissions.minimum_minor' => 2000, 'affiliates.commissions.maximum_minor' => 3000]);

        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-EXACT');

        expect($leg->fresh()->fulfilled_at)->not->toBeNull()
            ->and(AffiliateConversion::query()->where('external_reference', 'BRIDGE-EXACT')->firstOrFail()->commission_minor)->toBe(1000);
    });

    test('signed adjustments reconcile and reverse correctly throughout the merchant lifecycle', function (string $initialStatus): void {
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ADJUST');
        $root = AffiliateConversion::query()->where('external_reference', 'BRIDGE-ADJUST')->firstOrFail();
        $admin = app(ConversionAdministration::class);
        $balance = AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail();

        if ($initialStatus !== 'pending') {
            $admin->transition((string) $root->getKey(), 'approved');
        }

        if ($initialStatus === 'paid') {
            $admin->transition((string) $root->getKey(), 'paid');
        }

        $action = app(AdjustConversionLeg::class);
        $down = $action->execute((string) $leg->getKey(), 'REFUND', -4000, 'partial refund', newCommissionMinor: 600, commissionEvidenceReference: 'EVID-REFUND');
        $up = $action->execute((string) $leg->getKey(), 'CORRECTION', null, 'price correction', 7000, newCommissionMinor: 700, commissionEvidenceReference: 'EVID-CORRECTION');
        $retry = $action->execute((string) $leg->getKey(), 'CORRECTION', null, 'retry', 7000, newCommissionMinor: 700, commissionEvidenceReference: 'EVID-CORRECTION');

        expect($down->fulfilled_at)->not->toBeNull()
            ->and($up->fulfilled_at)->not->toBeNull()
            ->and(MerchantFundingReservation::query()->where('leg_id', $up->id)->sole()->status)->toBe('consumed')
            ->and(MerchantFundingReservation::query()->where('leg_id', $up->id)->sole()->consumed_at)->not->toBeNull()
            ->and(MerchantFundingMovement::query()->where('leg_id', $up->id)->where('type', 'consumption')->count())->toBe(1)
            ->and($retry->getKey())->toBe($up->getKey())
            ->and($up->revenue_minor)->toBe(1000)
            ->and(AffiliateConversion::query()->where('parent_conversion_id', $root->getKey())->where('conversion_type', 'adjustment')->count())->toBe(2)
            ->and(AffiliateConversion::query()->where('parent_conversion_id', $root->getKey())->where('conversion_type', 'adjustment')->sum('commission_minor'))->toEqual(-300)
            ->and($balance->fresh()->lifetime_earnings_minor)->toBe(700)
            ->and(app(LedgerReconciliationQuery::class)->reconcileLink((string) $this->link->getKey())['match'])->toBeTrue();

        expect(fn () => $action->execute((string) $leg->getKey(), 'CORRECTION', null, 'changed replay', 7100, newCommissionMinor: 710, commissionEvidenceReference: 'EVID-CORRECTION'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $action->execute((string) $leg->getKey(), 'OVER-REFUND', -7001, 'over refund', newCommissionMinor: 0, commissionEvidenceReference: 'EVID-OVER'))->toThrow(InvalidArgumentException::class);

        if ($initialStatus === 'pending') {
            expect($balance->fresh()->holding_minor)->toBe(700);
            $admin->transition((string) $root->getKey(), 'approved');
        }

        if ($initialStatus !== 'paid') {
            expect($balance->fresh()->holding_minor)->toBe(0)
                ->and($balance->fresh()->available_minor)->toBe(700);

            $allocation = app(PayoutConversionSelection::class)->scheduled((string) $this->affiliate->getKey(), 700, 'USD', 'test-payer', false, spl_object_id($root->getConnection()));
            expect($allocation->amountMinor)->toBe(700)
                ->and($allocation->conversionIds)->toHaveCount(3);
        } else {
            expect($balance->fresh()->available_minor)->toBe(-300);
        }

        app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'full reversal');

        expect($balance->fresh()->holding_minor)->toBe(0)
            ->and($balance->fresh()->available_minor)->toBe($initialStatus === 'paid' ? -1000 : 0)
            ->and($balance->fresh()->lifetime_earnings_minor)->toBe(0)
            ->and($down->fresh()->status)->toBe(LegStatus::Reversed)
            ->and($up->fresh()->status)->toBe(LegStatus::Reversed)
            ->and(app(LedgerReconciliationQuery::class)->reconcileLink((string) $this->link->getKey())['match'])->toBeTrue();
    })->with(['pending', 'approved', 'paid']);

    test('a cancelled adjustment receipt rolls back both ledgers and permits an exact retry', function (): void {
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ADJUST-VETO');
        $root = AffiliateConversion::query()->where('external_reference', 'BRIDGE-ADJUST-VETO')->firstOrFail();
        $balance = AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail();
        $veto = true;
        NetworkConversionLeg::saving(static function (NetworkConversionLeg $candidate) use (&$veto): bool {
            return ! ($veto && $candidate->adjustment_sequence !== null && $candidate->isDirty('fulfilled_at'));
        });

        $action = app(AdjustConversionLeg::class);

        expect(fn () => $action->execute((string) $leg->getKey(), 'VETO', -4000, 'partial refund', newCommissionMinor: 600, commissionEvidenceReference: 'EVID-VETO'))
            ->toThrow(RuntimeException::class, 'Adjustment fulfillment receipt persistence was cancelled.')
            ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->getKey())->count())->toBe(0)
            ->and(AffiliateConversion::query()->where('parent_conversion_id', $root->getKey())->count())->toBe(0)
            ->and($balance->fresh()->holding_minor)->toBe(1000);

        $veto = false;
        $adjustment = $action->execute((string) $leg->getKey(), 'VETO', -4000, 'partial refund', newCommissionMinor: 600, commissionEvidenceReference: 'EVID-VETO');

        expect($adjustment->fulfilled_at)->not->toBeNull()
            ->and($balance->fresh()->holding_minor)->toBe(600)
            ->and(AffiliateConversion::query()->where('parent_conversion_id', $root->getKey())->count())->toBe(1);
    });

    test('partial merchant receipts do not unlock creator earnings until full settlement', function (): void {
        $this->site->update(['require_settled_for_payout' => true]);
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-PARTIAL');
        $statement = app(GenerateMerchantStatement::class)->execute(
            (string) $this->site->getKey(),
            'USD',
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );
        app(IssueMerchantStatement::class)->execute($statement->id);
        app()->instance(MerchantPaymentVerifier::class, new class implements MerchantPaymentVerifier
        {
            public function verify(MerchantStatementSummary $statement, string $reference): ?VerifiedMerchantPayment
            {
                return new VerifiedMerchantPayment(
                    $statement->id,
                    $statement->siteId,
                    'provider',
                    $reference,
                    $reference,
                    $reference === 'FIRST' ? 400 : 600,
                    $statement->currency,
                    CarbonImmutable::now()->startOfSecond(),
                );
            }
        });

        $action = app(RecordMerchantPayment::class);
        $partial = $action->execute($statement->id, 'FIRST');

        expect($partial->status)->toBe(SettlementStatus::Issued)
            ->and($partial->received_minor)->toBe(400)
            ->and($leg->fresh()->fulfilled_at)->toBeNull()
            ->and(AffiliateConversion::query()->where('external_reference', 'BRIDGE-PARTIAL')->count())->toBe(0);

        expect(fn () => app(FulfillConversionLeg::class)->execute((string) $leg->getKey()))
            ->toThrow(RuntimeException::class, 'Pay-when-paid');

        $paid = $action->execute($statement->id, 'SECOND');
        $action->execute($statement->id, 'FIRST');

        expect($paid->hasConfirmedPayment())->toBeTrue()
            ->and($leg->fresh()->fulfilled_at)->not->toBeNull()
            ->and(AffiliateConversion::query()->where('external_reference', 'BRIDGE-PARTIAL')->count())->toBe(1)
            ->and($paid->payments()->count())->toBe(2);
    });

    test('a paid statement in another currency cannot authorize creator fulfillment', function (): void {
        $this->site->update(['require_settled_for_payout' => true]);
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-CURRENCY-GATE');
        $statement = app(GenerateMerchantStatement::class)->execute(
            (string) $this->site->getKey(),
            'USD',
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );
        $statement->forceFill(['currency' => 'MYR'])->save();
        app(IssueMerchantStatement::class)->execute((string) $statement->getKey());

        expect(fn () => app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'CURRENCY-GATE'))
            ->toThrow(RuntimeException::class, 'Pay-when-paid')
            ->and(fn () => app(FulfillConversionLeg::class)->execute((string) $leg->getKey()))
            ->toThrow(RuntimeException::class, 'Pay-when-paid')
            ->and($leg->fresh()->fulfilled_at)->toBeNull()
            ->and(AffiliateConversion::query()->where('external_reference', 'BRIDGE-CURRENCY-GATE')->count())->toBe(0);
    });

    test('reversals credit exactly the recognized merchant amounts without billing unrecognized reductions', function (): void {
        $this->offer->forceFill(['network_fee_bp' => 2000])->save();
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BILLED-REVERSAL');
        $generate = fn () => app(GenerateMerchantStatement::class)->execute(
            (string) $this->site->getKey(),
            'USD',
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );
        $invoice = $generate();
        app(IssueMerchantStatement::class)->execute($invoice->id);

        $adjustment = app(AdjustConversionLeg::class)->execute($leg->id, 'BEFORE-CREDIT', -4000, 'partial refund', newCommissionMinor: 600, commissionEvidenceReference: 'CREDIT-EVIDENCE');
        $reversal = app(ReverseConversionLeg::class)->execute($leg->id, 'full refund');

        expect($reversal->commission_minor)->toBe(-600)
            ->and($reversal->statement_credit_commission_minor)->toBe(-1000)
            ->and($reversal->statement_credit_fee_minor)->toBe(-200)
            ->and($reversal->statement_credit_payout_minor)->toBe(-800)
            ->and($adjustment->fresh()->statement_recognized)->toBeFalse()
            ->and($invoice->fresh()->commission_minor)->toBe(1000);

        $receivables = app(MerchantReceivables::class)->execute();

        expect($receivables['unbilled'][$this->site->id . '|USD']['commission_minor'])->toBe(-1000)
            ->and($receivables['outstanding'][$this->site->id . '|USD']['commission_minor'])->toBe(1000);

        $credit = $generate();

        expect($credit->commission_minor)->toBe(-1000)
            ->and($credit->fee_minor)->toBe(-200)
            ->and($credit->payout_minor)->toBe(-800)
            ->and($credit->gross_revenue_minor)->toBe(-10000)
            ->and($credit->leg_count)->toBe(0)
            ->and(fn () => $generate())->toThrow(InvalidArgumentException::class, 'No billable')
            ->and(MerchantStatement::query()->count())->toBe(2);

        app(VoidMerchantStatement::class)->execute($invoice->id);
        app(VoidMerchantStatement::class)->execute($credit->id);
        $rebilled = $generate();

        expect($rebilled->commission_minor)->toBe(0)
            ->and($rebilled->fee_minor)->toBe(0)
            ->and($rebilled->payout_minor)->toBe(0)
            ->and($leg->fresh()->statement_id)->toBe($rebilled->id)
            ->and($reversal->fresh()->statement_id)->toBe($rebilled->id)
            ->and($adjustment->fresh()->statement_id)->toBeNull();
    });

    test('a reversal before statement recognition creates no merchant credit or charge', function (): void {
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'UNBILLED-REVERSAL');
        $reversal = app(ReverseConversionLeg::class)->execute($leg->id, 'full refund');

        $generate = fn () => app(GenerateMerchantStatement::class)->execute(
            (string) $this->site->getKey(),
            'USD',
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );

        expect($generate)->toThrow(InvalidArgumentException::class, 'No billable')
            ->and($reversal->statement_credit_commission_minor)->toBeNull()
            ->and(MerchantStatement::query()->count())->toBe(0)
            ->and($leg->fresh()->statement_id)->toBeNull()
            ->and($reversal->fresh()->statement_id)->toBeNull();
    });

    test('statement transitions roll back cancelled persistence and emit issuance only once', function (): void {
        $this->site->update(['require_settled_for_payout' => true]);
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-STATEMENT-VETO');
        $generate = fn () => app(GenerateMerchantStatement::class)->execute(
            (string) $this->site->getKey(),
            'USD',
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );
        $veto = true;
        MerchantStatement::saving(static function (MerchantStatement $candidate) use (&$veto): bool {
            return ! ($veto && $candidate->exists);
        });

        expect($generate)->toThrow(LogicException::class, 'Merchant statement totals persistence was cancelled.')
            ->and(MerchantStatement::query()->count())->toBe(0)
            ->and($leg->fresh()->statement_id)->toBeNull();

        $veto = false;
        $statement = $generate();
        $veto = true;
        Event::fake([MerchantStatementIssued::class]);

        expect(fn () => app(IssueMerchantStatement::class)->execute((string) $statement->getKey()))
            ->toThrow(RuntimeException::class, 'Merchant statement issuance was cancelled.')
            ->and($statement->fresh()->status)->toBe(SettlementStatus::Draft);

        Event::assertNotDispatched(MerchantStatementIssued::class);

        expect(fn () => app(VoidMerchantStatement::class)->execute((string) $statement->getKey()))
            ->toThrow(LogicException::class, 'Merchant statement void was cancelled.')
            ->and($leg->fresh()->statement_id)->toBe($statement->getKey())
            ->and($statement->fresh()->status)->toBe(SettlementStatus::Draft);

        $veto = false;
        app(IssueMerchantStatement::class)->execute((string) $statement->getKey());
        app(IssueMerchantStatement::class)->execute((string) $statement->getKey());

        Event::assertDispatchedTimes(MerchantStatementIssued::class, 1);
        expect($statement->fresh()->status)->toBe(SettlementStatus::Issued);
    });

    test('adjustments before merchant settlement are fulfilled with the root at its net payout', function (): void {
        $this->site->update(['require_settled_for_payout' => true]);
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-DEFERRED');
        $adjustment = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'DEFERRED-REFUND', -4000, 'partial refund', newCommissionMinor: 600, commissionEvidenceReference: 'EVID-DEFERRED');

        expect($leg->fresh()->fulfilled_at)->toBeNull()
            ->and($adjustment->fulfilled_at)->toBeNull()
            ->and(AffiliateConversion::query()->where('external_reference', 'BRIDGE-DEFERRED')->count())->toBe(0);

        $statement = app(GenerateMerchantStatement::class)->execute(
            (string) $this->site->getKey(),
            'USD',
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );

        expect($statement->leg_count)->toBe(1)
            ->and($statement->payout_minor)->toBe(600);

        app(IssueMerchantStatement::class)->execute((string) $statement->getKey());
        app(RecordMerchantPayment::class)->execute((string) $statement->getKey(), 'SETTLEMENT');

        expect($leg->fresh()->fulfilled_at)->not->toBeNull()
            ->and($adjustment->fresh()->fulfilled_at)->not->toBeNull()
            ->and(AffiliateConversion::query()->where('external_reference', 'BRIDGE-DEFERRED')->count())->toBe(2)
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->holding_minor)->toBe(600)
            ->and(app(LedgerReconciliationQuery::class)->reconcileLink((string) $this->link->getKey())['match'])->toBeTrue();
    });

    test('upward adjustment waits for its own paid statement even when its root is paid', function (bool $settleAdjustmentFirst): void {
        $this->site->update(['require_settled_for_payout' => true]);
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-TWO-STATEMENTS');
        $generate = app(GenerateMerchantStatement::class);
        $pay = app(RecordMerchantPayment::class);
        $statementOne = $generate->execute((string) $this->site->getKey(), 'USD', CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());
        app(IssueMerchantStatement::class)->execute((string) $statementOne->getKey());

        $adjustment = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'UP', 2000, 'price correction', newCommissionMinor: 1200, commissionEvidenceReference: 'EVID-UP');
        $statementTwo = $generate->execute((string) $this->site->getKey(), 'USD', CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());

        expect($statementTwo->leg_count)->toBe(0)
            ->and($statementTwo->payout_minor)->toBe(200)
            ->and($adjustment->fresh()->fulfilled_at)->toBeNull()
            ->and(MerchantFundingReservation::query()->where('leg_id', $adjustment->id)->sole()->status)->toBe('reserved');

        app(IssueMerchantStatement::class)->execute((string) $statementTwo->getKey());
        $pay->execute((string) ($settleAdjustmentFirst ? $statementTwo : $statementOne)->getKey(), 'SETTLEMENT-FIRST');

        expect($adjustment->fresh()->fulfilled_at)->toBeNull()
            ->and($leg->fresh()->fulfilled_at !== null)->toBe(! $settleAdjustmentFirst);

        $pay->execute((string) ($settleAdjustmentFirst ? $statementOne : $statementTwo)->getKey(), 'SETTLEMENT-SECOND');

        expect($leg->fresh()->fulfilled_at)->not->toBeNull()
            ->and($adjustment->fresh()->fulfilled_at)->not->toBeNull()
            ->and(MerchantFundingReservation::query()->where('leg_id', $adjustment->id)->sole()->status)->toBe('consumed')
            ->and(MerchantFundingMovement::query()->where('leg_id', $adjustment->id)->where('type', 'consumption')->count())->toBe(1);

        $after = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'AFTER', 1000, 'after settlement', newCommissionMinor: 1300, commissionEvidenceReference: 'EVID-AFTER');
        $refund = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'REFUND', -1000, 'refund', newCommissionMinor: 1200, commissionEvidenceReference: 'EVID-REFUND');

        expect($after->fresh()->fulfilled_at)->toBeNull()
            ->and($refund->fresh()->fulfilled_at)->not->toBeNull()
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->holding_minor)->toBe(1100);

        $statementThree = $generate->execute((string) $this->site->getKey(), 'USD', CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());
        app(IssueMerchantStatement::class)->execute((string) $statementThree->getKey());
        expect($statementThree->commission_minor)->toBe(0)
            ->and(fn () => $pay->execute((string) $statementThree->getKey(), 'SETTLEMENT-THIRD'))
            ->toThrow(InvalidArgumentException::class, 'Independent payment confirmation');

        expect($after->fresh()->fulfilled_at)->toBeNull()
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->holding_minor)->toBe(1100);
    })->with([false, true]);

    test('reporting counts root conversions and pending locks without losing adjustment amounts', function (): void {
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-REPORT');
        app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'REFUND', -4000, 'partial refund', newCommissionMinor: 600, commissionEvidenceReference: 'EVID-REFUND');

        $statistics = app(ConversionStatisticsReader::class);
        $id = (string) $this->affiliate->getKey();
        $connection = spl_object_id((new AffiliateConversion)->getConnection());
        $report = app(ConversionReportingReader::class)->money(affiliateId: $id);
        $totals = $statistics->totals($id, 'USD', $connection);
        $combined = $statistics->totalsForAffiliates([$id], 'USD', $connection);
        $subjects = app(ConversionReportingReader::class)->bySubject(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());

        expect($report[0]->conversions)->toBe(1)
            ->and($report[0]->revenueMinor)->toBe(6000)
            ->and($report[0]->commissionMinor)->toBe(600)
            ->and($statistics->count([$id], $connection))->toBe(1)
            ->and($totals[0]->count)->toBe(1)
            ->and($totals[0]->commissionMinor)->toBe(600)
            ->and($combined[0]->count)->toBe(1)
            ->and($combined[0]->revenueMinor)->toBe(6000)
            ->and($subjects[0]->conversions)->toBe(1)
            ->and($subjects[0]->revenueMinor)->toBe(6000);

        $this->offer->update(['locking_days' => 7]);
        $pending = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-PENDING-COUNT');
        app(AdjustConversionLeg::class)->execute((string) $pending->getKey(), 'REFUND', -1000, 'partial refund', newCommissionMinor: 900, commissionEvidenceReference: 'EVID-PENDING');

        expect($pending->status)->toBe(LegStatus::Pending)
            ->and(app(LedgerApi::class)->countPendingLegsUnscoped())->toBe(1);
    });

    test('currency mismatch against offer pricing currency keeps commission at zero', function (): void {
        $this->link->update(['currency' => null]);

        recordBridgeConversion($this->link, 10000, 'MYR', 'BRIDGE-FX-1', commissionMinor: 0);

        $leg = NetworkConversionLeg::query()->where('external_reference', 'BRIDGE-FX-1')->firstOrFail();

        expect($leg->commission_minor)->toBe(0)
            ->and($leg->commission_currency)->toBe('USD')
            ->and($this->link->fresh()->revenue)->toBe(10000);
    });

    test('records counter-only without a leg or merchant posting', function (): void {
        Event::fake([NetworkConversionRecorded::class]);

        app(RecordLinkCounters::class)->execute((string) $this->link->getKey(), 10000, 1);
        app(RecordLinkCounters::class)->execute((string) $this->link->getKey(), 10000, 1);

        expect(AffiliateConversion::query()->where('source_ref', (string) $this->link->getKey())->count())->toBe(0)
            ->and(NetworkConversionLeg::query()->exists())->toBeFalse()
            ->and($this->link->fresh()->conversions)->toBe(2);

        Event::assertNotDispatched(NetworkConversionRecorded::class);
    });

    test('reconciliation matches a fully posted link', function (): void {
        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-ORDER-4');

        $report = app(LedgerReconciliationQuery::class)->reconcileLink((string) $this->link->getKey());

        expect($report['match'])->toBeTrue()
            ->and($report['network']['conversions'])->toBe(1)
            ->and($report['legs']['posted'])->toBe(1);
    });

    test('reconciliation flags a link with missing ledger rows', function (): void {
        app(RecordLinkCounters::class)->execute((string) $this->link->getKey(), 10000, 1);

        $report = app(LedgerReconciliationQuery::class)->reconcileLink((string) $this->link->getKey());

        expect($report['match'])->toBeFalse()
            ->and($report['differences'])->not->toBe([]);
    });

    test('reconciliation flags active merchant rows without a posted network leg', function (): void {
        $draft = new ExternalConversion(
            source: 'marketplace',
            sourceScope: (string) $this->site->getKey(),
            sourceRef: (string) $this->link->getKey(),
            affiliateId: (string) $this->affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'CAD',
            externalReference: 'BRIDGE-ORPHAN-1',
            commissionMinor: 500,
            occurredAt: CarbonImmutable::now(),
        );

        expect(fn () => app(MerchantLedger::class)->postExternalConversion($draft))
            ->toThrow(InvalidArgumentException::class, 'Network external posting requires an accepted commercial obligation.')
            ->and(AffiliateConversion::query()->count())->toBe(0);

        AffiliateConversion::create([
            'affiliate_id' => $this->affiliate->id,
            'affiliate_code' => $this->affiliate->code,
            'origin' => 'marketplace',
            'source_scope' => $this->site->id,
            'source_ref' => $this->link->id,
            'external_reference' => 'BRIDGE-ORPHAN-1',
            'conversion_type' => 'external',
            'event_type' => 'purchase',
            'value_minor' => 10000,
            'commission_minor' => 500,
            'commission_currency' => 'CAD',
            'status' => 'pending',
            'occurred_at' => CarbonImmutable::now(),
        ]);

        $report = app(LedgerReconciliationQuery::class)->reconcileLink((string) $this->link->getKey());

        expect($report['match'])->toBeFalse()
            ->and($report['differences'])->toContain('merchant postings differ in CAD: legs 0/0 vs postings 1/500 (count/payout)');
    });

    test('only a commercial reversal reverses the network obligation and clears its balance', function (): void {
        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-REVERSE-1');

        $leg = NetworkConversionLeg::query()->where('external_reference', 'BRIDGE-REVERSE-1')->firstOrFail();
        $conversion = AffiliateConversion::query()->where('external_reference', 'BRIDGE-REVERSE-1')->firstOrFail();
        expect($conversion->accepted_external_leg_id)->toBe($leg->id)
            ->and(fn () => app(ReverseAffiliateConversion::class)->handle($conversion, 'merchant refund'))
            ->toThrow(InvalidArgumentException::class, 'Network reversal requires an accepted commercial correction.')
            ->and(fn () => app(MerchantLedger::class)->adjustPosted('marketplace', $this->site->id, 'BRIDGE-REVERSE-1', 'FORGED', -1000, -100, 'unverified adjustment'))
            ->toThrow(InvalidArgumentException::class, 'Network adjustment requires an accepted commercial correction.');

        $firstCompanion = app(ReverseConversionLeg::class)->execute($leg->id, 'merchant refund');
        $secondCompanion = app(ReverseConversionLeg::class)->execute($leg->id, 'merchant refund');
        $balance = AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->first()->fresh();

        expect($firstCompanion->getKey())->toBe($secondCompanion->getKey())
            ->and($leg->fresh()->status)->toBe(LegStatus::Reversed)
            ->and(NetworkConversionLeg::query()->where('metadata->reverses_id', (string) $leg->getKey())->count())->toBe(1)
            ->and($balance->holding_minor)->toBe(0)
            ->and($balance->available_minor)->toBe(0)
            ->and($balance->lifetime_earnings_minor)->toBe(0);
    });

    test('cancelled native reversal writes leave both ledgers and creator balance unchanged', function (bool $cancelCompanion): void {
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-NATIVE-REVERSAL-CANCEL');
        $conversion = AffiliateConversion::query()->where('external_reference', 'BRIDGE-NATIVE-REVERSAL-CANCEL')->firstOrFail();
        app(ConversionAdministration::class)->transition($conversion->id, 'approved');
        app(ConversionAdministration::class)->transition($conversion->id, 'paid');
        $conversion->refresh();
        $initial = $conversion->status::class;
        $cancel = true;

        AffiliateConversion::saving(static function (AffiliateConversion $row) use (&$cancel, $cancelCompanion, $conversion): ?bool {
            if ($cancel && ($cancelCompanion ? $row->conversion_type === 'reversal' : $row->getKey() === $conversion->getKey() && $row->isDirty('status'))) {
                return false;
            }

            return null;
        });

        expect(fn () => app(ReverseConversionLeg::class)->execute($leg->id, 'merchant refund'))
            ->toThrow(RuntimeException::class, $cancelCompanion ? 'Conversion reversal companion creation was cancelled.' : 'Conversion reversal was cancelled.')
            ->and($conversion->fresh()->status::class)->toBe($initial)
            ->and($leg->fresh()->status)->toBe(LegStatus::Posted)
            ->and(AffiliateConversion::query()->where('parent_conversion_id', $conversion->getKey())->count())->toBe(0)
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->available_minor)->toBe(0);

        $cancel = false;
        app(ReverseConversionLeg::class)->execute($leg->id, 'merchant refund');

        expect($leg->fresh()->status)->toBe(LegStatus::Reversed);
    })->with([false, true]);

    test('cancelled native void cannot change either ledger or creator balance', function (): void {
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-NATIVE-VOID-CANCEL');
        $conversion = AffiliateConversion::query()->where('external_reference', 'BRIDGE-NATIVE-VOID-CANCEL')->firstOrFail();
        $initial = $conversion->status::class;
        $cancel = true;

        AffiliateConversion::saving(static function (AffiliateConversion $row) use (&$cancel, $conversion): ?bool {
            if ($cancel && $row->getKey() === $conversion->getKey() && $row->isDirty('status')) {
                return false;
            }

            return null;
        });

        expect(fn () => app(ReverseConversionLeg::class)->execute($leg->id, 'merchant cancellation'))
            ->toThrow(RuntimeException::class, 'Conversion void was cancelled.')
            ->and($conversion->fresh()->status::class)->toBe($initial)
            ->and($leg->fresh()->status)->toBe(LegStatus::Posted)
            ->and(AffiliateBalance::query()->where('affiliate_id', $this->affiliate->getKey())->where('currency', 'USD')->firstOrFail()->holding_minor)->toBe(1000);

        $cancel = false;
        app(ReverseConversionLeg::class)->execute($leg->id, 'merchant cancellation');

        expect($leg->fresh()->status)->toBe(LegStatus::Reversed);
    });

    test('missing creator reversal receipt rolls back the commercial reversal', function (): void {
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-MISSING-REVERSAL');
        $ledger = app(NetworkLedger::class);
        $missing = mock(NetworkLedger::class);
        $missing->shouldReceive('voidPosting')->once()->andReturnNull();
        app()->instance(NetworkLedger::class, $missing);

        expect(fn () => app(ReverseConversionLeg::class)->execute($leg->id, 'refund'))
            ->toThrow(RuntimeException::class, 'Merchant ledger failed to reverse the fulfilled conversion.')
            ->and($leg->fresh()->status)->toBe(LegStatus::Posted)
            ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->id)->count())->toBe(0)
            ->and($this->link->fresh()->conversions)->toBe(1);

        app()->instance(NetworkLedger::class, $ledger);
        app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

        expect($leg->fresh()->status)->toBe(LegStatus::Reversed);
    });

    test('corrections cannot credit or debit a different merchant funding currency', function (): void {
        $this->site->update(['prepaid_balance_minor' => 5000, 'budget_currency' => 'USD']);
        $leg = recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-FUNDING-CURRENCY');
        $this->site->update(['budget_currency' => 'MYR']);

        expect(fn () => app(AdjustConversionLeg::class)->execute($leg->id, 'REFUND', -4000, 'partial refund', newCommissionMinor: 600, commissionEvidenceReference: 'EVID-FX'))
            ->toThrow(InvalidArgumentException::class, 'Commission currency does not match merchant funding currency.')
            ->and(fn () => app(ReverseConversionLeg::class)->execute($leg->id, 'refund'))
            ->toThrow(InvalidArgumentException::class, 'Commission currency does not match merchant funding currency.')
            ->and($leg->fresh()->status)->toBe(LegStatus::Posted)
            ->and(NetworkConversionLeg::query()->where('parent_leg_id', $leg->id)->count())->toBe(0)
            ->and($this->site->fresh()->prepaid_balance_minor)->toBe(4000);

        $this->site->update(['budget_currency' => 'USD']);
        app(ReverseConversionLeg::class)->execute($leg->id, 'refund');

        expect($this->site->fresh()->prepaid_balance_minor)->toBe(5000);
    });

    test('a commercial reversal voids the matching non-paid native posting', function (): void {
        recordBridgeConversion($this->link, 10000, 'USD', 'BRIDGE-VOID-1');

        $leg = NetworkConversionLeg::query()->where('external_reference', 'BRIDGE-VOID-1')->firstOrFail();
        $conversion = AffiliateConversion::query()->where('external_reference', 'BRIDGE-VOID-1')->firstOrFail();

        expect(fn () => app(VoidAffiliateConversion::class)->handle($conversion, 'merchant cancellation'))
            ->toThrow(InvalidArgumentException::class, 'Network reversal requires an accepted commercial correction.');

        app(ReverseConversionLeg::class)->execute($leg->id, 'merchant cancellation');

        expect($leg->fresh()->status)->toBe(LegStatus::Reversed)
            ->and($conversion->fresh()->status->getValue())->toBe('rejected')
            ->and(NetworkConversionLeg::query()->where('metadata->reverses_id', (string) $leg->getKey())->count())->toBe(1);
    });
});

test('credit settlement closes the merchant receivable without releasing cash-gated creator earnings', function (): void {
    $this->site->update(['require_settled_for_payout' => true]);
    $leg = recordBridgeConversion($this->link, 10000, 'USD', 'CREDIT-SETTLED-GATE');
    $statement = app(GenerateMerchantStatement::class)->execute(
        (string) $this->site->getKey(),
        'USD',
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );
    app(IssueMerchantStatement::class)->execute($statement->id);
    $credit = MerchantStatement::factory()->forSite($this->site)->issued()->create([
        'currency' => 'USD',
        'commission_minor' => -1000,
    ]);

    app()->instance(MerchantCreditAuthorization::class, new class implements MerchantCreditAuthorization
    {
        public function authorize(MerchantStatementSummary $credit, MerchantStatementSummary $statement, int $amountMinor, string $reference): bool
        {
            return true;
        }
    });

    $settled = app(AllocateMerchantCredit::class)->execute($credit->id, $statement->id, 1000, 'CREDIT-GATE-AUTH');

    expect($settled->hasConfirmedCreditSettlement())->toBeTrue()
        ->and($settled->hasConfirmedPayment())->toBeFalse()
        ->and($leg->fresh()->fulfilled_at)->toBeNull()
        ->and(fn () => app(FulfillConversionLeg::class)->execute($leg->id))->toThrow(RuntimeException::class, 'Pay-when-paid')
        ->and(AffiliateConversion::query()->where('external_reference', 'CREDIT-SETTLED-GATE')->count())->toBe(0);
});
