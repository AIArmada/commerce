<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\FinancialRevenueRateProvider;
use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Contracts\PayoutSettlementVerifier;
use AIArmada\Affiliates\Data\ExternalConversion;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantCorrectionEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityClaims;
use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventIdentityConflict;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedInvoiceAllocation;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantCorrection;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedServiceAuthorization;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\MerchantEventPosting;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Conversions\Api\AuthoritativeConversionSource;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionReconciliation;
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\EntryPoints\Jobs\ReconcileVerifiedServicePayment;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateReconciliationDiscrepancy;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Payouts\Actions\CreatePayout;
use AIArmada\Affiliates\Features\Payouts\Actions\UpdatePayoutStatus;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Commerce\Tests\Support\FixturePayoutSettlementVerifier;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

test('standalone verified service posting calculates native program commission and binds a single financial route', function (bool $settleBeforeRefund): void {
    OwnerContext::withOwner(null, function () use ($settleBeforeRefund): void {
        if ($settleBeforeRefund) {
            config()->set('affiliates.commissions.auto_approve', false);
            config()->set('affiliates.commissions.default_status', 'qualified');
            config()->set('affiliates.payouts.maturity_days', 30);
        }

        $affiliate = createTestAffiliate(['code' => 'VERIFIED-SERVICE', 'currency' => 'MYR']);
        $program = AffiliateProgram::query()->create([
            'name' => 'Service program',
            'slug' => 'service-' . Str::uuid(),
            'status' => 'active',
            'commission_type' => 'percentage',
            'default_commission_rate_basis_points' => 1500,
            'currency' => 'MYR',
            'cookie_lifetime_days' => 30,
        ]);
        $touch = CarbonImmutable::now()->subMinutes(5)->startOfSecond();
        $at = CarbonImmutable::now()->subMinute()->startOfSecond();
        AffiliateProgramMembership::query()->create([
            'affiliate_id' => $affiliate->id,
            'program_id' => $program->id,
            'status' => 'approved',
            'applied_at' => $touch,
            'approved_at' => $touch,
        ]);
        $attribution = AffiliateAttribution::query()->create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'affiliate_program_id' => $program->id,
            'subject_type' => 'service',
            'subject_key' => 'service-1',
            'cookie_value' => 'service-' . Str::uuid(),
            'cart_instance' => 'default',
            'last_referred_at' => $touch,
        ]);

        foreach (['service_paid', 'invoice_line_paid', 'deposit_paid', 'installment_paid', 'milestone_paid'] as $eventType) {
            $draft = new ExternalConversion('arbitrary-source', 'merchant-1', 'forged', $affiliate->id, 4000, 'MYR', 'forged-payment', 9000, $at, eventType: $eventType, programId: $program->id);

            expect(fn () => app(MerchantLedger::class)->postExternalConversion($draft))->toThrow(InvalidArgumentException::class);
        }
        expect(AffiliateConversion::query()->count())->toBe(0);

        $posting = app(VerifiedServicePosting::class);
        expect(fn () => $posting->postVerifiedService('merchant-1', 'payment-1', 'installment_paid'))->toThrow(InvalidArgumentException::class);

        $event = new VerifiedMerchantEvent(
            'pos',
            'event-1',
            'merchant-1',
            'payment-1',
            'installment_paid',
            4000,
            'MYR',
            $at,
            $touch,
            invoiceAllocation: new VerifiedInvoiceAllocation('invoice-1', 'line-1', 'payment-1', 4000, 4000, 10000),
            engineAttributionId: $attribution->id,
        );
        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $verifier->shouldReceive('verify')->with('merchant-1', 'payment-1', 'installment_paid')->times(7)->andReturn($event, $event, $event, $event, null, $event, $event);
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

        $attribution->update(['expires_at' => $at]);
        expect(fn () => $posting->postVerifiedService('merchant-1', 'payment-1', 'installment_paid'))->toThrow(InvalidArgumentException::class, 'outside the attribution window')
            ->and(AffiliateConversion::query()->count())->toBe(0);
        $attribution->update(['expires_at' => $at->addSecond()]);

        $actor = 'customer';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function () use (&$actor): string {
            return $actor;
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);
        $evidenceClaims = app(ConversionEvidenceClaims::class);
        $deadline = CarbonImmutable::now()->addDay();
        $claim = $evidenceClaims->submit('merchant-1', 'payment-1', 'installment_paid', 6000, 'MYR', 'receipt-1', 'claim-1', $deadline);
        $actor = 'reviewer';
        $resolved = $evidenceClaims->transition('merchant-1', $claim->id, ConversionEvidenceClaimAction::Corroborate, 'review-1', 1, reasonCode: 'verified', appealDeadline: $deadline);

        expect($resolved->reportedMinor)->toBe(6000)
            ->and($resolved->verifiedRevenueMinor)->toBe(4000)
            ->and(AffiliateConversion::query()->count())->toBe(0)
            ->and(fn () => $posting->postVerifiedService('merchant-1', 'payment-1', 'installment_paid'))->toThrow(MerchantEventIdentityConflict::class)
            ->and(MerchantEventPosting::query()->count())->toBe(0);

        $approval = Mockery::mock(VerifiedServiceAuthorization::class);
        $approval->shouldReceive('approvalReference')->with($event, 'engine')->once()->andReturnNull();
        app()->instance(VerifiedServiceAuthorization::class, $approval);
        expect(fn () => $posting->postVerifiedService('merchant-1', 'payment-1', 'installment_paid'))->toThrow(MerchantEventIdentityConflict::class)
            ->and(AffiliateConversion::query()->count())->toBe(0);

        $approved = Mockery::mock(VerifiedServiceAuthorization::class);
        $approved->shouldReceive('approvalReference')->with($event, 'engine')->once()->andReturn('approved-service-policy-1');
        app()->instance(VerifiedServiceAuthorization::class, $approved);

        $job = ReconcileVerifiedServicePayment::forCurrentOwner('merchant-1', 'payment-1', 'installment_paid');
        expect(fn () => $job->handle($posting))->toThrow(InvalidArgumentException::class)
            ->and(AffiliateConversion::query()->count())->toBe(0);
        $job->handle($posting);

        $first = app(MerchantLedger::class)->findPosting(VerifiedServicePosting::SOURCE, 'merchant-1', 'payment-1', 'installment_paid') ?? throw new RuntimeException('Reconciled service posting missing.');
        $program->update(['default_commission_rate_basis_points' => 9000]);
        $second = $posting->postVerifiedService('merchant-1', 'payment-1', 'installment_paid');

        expect($first->commissionMinor)->toBe(600)
            ->and($second->id)->toBe($first->id)
            ->and($second->commissionMinor)->toBe(600)
            ->and(AffiliateConversion::query()->count())->toBe(1)
            ->and(MerchantEventPosting::query()->sole()->route)->toBe('engine')
            ->and(MerchantEventPosting::query()->sole()->service_approval_hash)->toBeString();

        $verifiedConversion = AffiliateConversion::query()->findOrFail($first->id);
        $source = Mockery::mock(AuthoritativeConversionSource::class);
        $source->shouldReceive('expectedSales')->andReturn([[
            'external_reference' => $verifiedConversion->external_reference,
            'affiliate_id' => $verifiedConversion->affiliate_id,
            'program_id' => $program->id,
            'value_minor' => 4000,
            'commission_minor' => 600,
            'currency' => 'MYR',
            'occurred_at' => $at,
            'event_type' => $verifiedConversion->event_type,
            'conversion_type' => $verifiedConversion->conversion_type,
            'origin' => $verifiedConversion->origin,
            'source_scope' => $verifiedConversion->source_scope,
            'source_ref' => $verifiedConversion->source_ref,
            'refunded_value_minor' => 1000,
            'refunded_commission_minor' => 150,
        ]]);
        app()->instance(AuthoritativeConversionSource::class, $source);

        $reconciliation = app(ConversionReconciliation::class);
        $reconciliation->run();
        $discrepancy = AffiliateReconciliationDiscrepancy::query()
            ->where('conversion_id', $first->id)
            ->where('kind', 'missing_refund_reversal')
            ->sole();

        expect($reconciliation->resolve($discrepancy->id))->toMatchArray([
            'action' => 'unresolved',
            'reason' => 'external posting requires authoritative correction',
        ])->and($discrepancy->fresh()->status)->toBe('open')
            ->and(AffiliateConversion::query()->count())->toBe(1);

        $connection = (new AffiliateConversion)->getConnection();
        expect(fn () => $connection->transaction(fn () => app(MerchantEventIdentityClaims::class)->bindPosting($event, 'network', spl_object_id($connection))))->toThrow(MerchantEventIdentityConflict::class)
            ->and(fn () => app(MerchantLedger::class)->postExternalConversion(new ExternalConversion(VerifiedServicePosting::SOURCE, 'merchant-1', 'forged', $affiliate->id, 4000, 'MYR', 'payment-2', 9000, $at)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => AffiliateConversion::query()->sole()->update(['commission_minor' => 9999]))->toThrow(LogicException::class);

        expect(fn () => app(MerchantLedger::class)->adjustPosted(VerifiedServicePosting::SOURCE, 'merchant-1', 'payment-1', 'forged', -1000, -900, 'unverified', 'installment_paid'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $posting->correctVerifiedService('merchant-1', 'payment-1', 'installment_paid', 'refund-1'))->toThrow(InvalidArgumentException::class);

        $payout = null;

        if ($settleBeforeRefund) {
            $conversion = AffiliateConversion::query()->findOrFail($first->id);
            $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->where('currency', 'MYR')->where('payer_reference', $conversion->payer_reference)->sole();
            expect($conversion->status->equals(QualifiedConversion::class))->toBeTrue()
                ->and($balance->holding_minor)->toBe(600)
                ->and($balance->available_minor)->toBe(0)
                ->and(app(ConversionMaturity::class)->mature($first->id))->toBeFalse()
                ->and(fn () => app(CreatePayout::class)->handle([$first->id]))->toThrow(InvalidArgumentException::class);

            config()->set('affiliates.payouts.maturity_days', 0);
            expect(app(ConversionMaturity::class)->mature($first->id))->toBeTrue()
                ->and(app(ConversionMaturity::class)->mature($first->id))->toBeFalse()
                ->and($conversion->refresh()->status->equals(ApprovedConversion::class))->toBeTrue()
                ->and($balance->refresh()->holding_minor)->toBe(0)
                ->and($balance->available_minor)->toBe(600);

            $payout = app(CreatePayout::class)->handle([$first->id]);
            expect($payout->total_minor)->toBe(600)
                ->and($payout->payer_reference)->toBe($conversion->payer_reference)
                ->and($balance->refresh()->available_minor)->toBe(0)
                ->and(fn () => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))->toThrow(PayoutCompletionBlockedException::class);

            app()->instance(PayoutSettlementVerifier::class, new FixturePayoutSettlementVerifier);
            $payout = app(UpdatePayoutStatus::class)->handle($payout->refresh(), 'completed');
            expect($payout->status->equals(CompletedPayout::class))->toBeTrue()
                ->and($payout->settlement_confirmation_key)->not->toBeNull()
                ->and($conversion->refresh()->status->equals(PaidConversion::class))->toBeTrue()
                ->and($conversion->affiliate_payout_id)->toBe($payout->id);
        }

        $administration = app(ConversionAdministration::class);
        expect(fn () => $administration->reverse($first->id, 'unverified'))->toThrow(InvalidArgumentException::class, 'independent correction API')
            ->and(fn () => $administration->voidConversion($first->id, 'unverified'))->toThrow(InvalidArgumentException::class, 'independent correction API')
            ->and(fn () => $administration->transition($first->id, 'reversed'))->toThrow(InvalidArgumentException::class, 'independent correction API')
            ->and(fn () => $administration->transition($first->id, 'rejected'))->toThrow(InvalidArgumentException::class, 'independent correction API')
            ->and(AffiliateConversion::query()->count())->toBe(1);

        $correctionAt = CarbonImmutable::now()->startOfSecond();
        $refund = new VerifiedMerchantCorrection('pos', 'refund-event-1', 'pos', 'event-1', 'merchant-1', 'payment-1', 'installment_paid', 'refund-1', 'adjust', 4000, 3000, 'MYR', $correctionAt);
        $full = new VerifiedMerchantCorrection('pos', 'refund-event-2', 'pos', 'event-1', 'merchant-1', 'payment-1', 'installment_paid', 'refund-2', 'adjust', 3000, 0, 'MYR', $correctionAt);
        $corrections = Mockery::mock(MerchantCorrectionEvidenceVerifier::class);
        $corrections->shouldReceive('verify')->with('merchant-1', 'payment-1', 'installment_paid', 'refund-1', 'adjust')->twice()->andReturn($refund);
        $corrections->shouldReceive('verify')->with('merchant-1', 'payment-1', 'installment_paid', 'refund-2', 'adjust')->once()->andReturn($full);
        app()->instance(MerchantCorrectionEvidenceVerifier::class, $corrections);

        $adjustment = $posting->correctVerifiedService('merchant-1', 'payment-1', 'installment_paid', 'refund-1');
        expect($adjustment->commissionMinor)->toBe(-150)
            ->and($posting->correctVerifiedService('merchant-1', 'payment-1', 'installment_paid', 'refund-1')->id)->toBe($adjustment->id)
            ->and($posting->correctVerifiedService('merchant-1', 'payment-1', 'installment_paid', 'refund-2')->commissionMinor)->toBe(-450)
            ->and(AffiliateConversion::query()->count())->toBe(3)
            ->and((int) AffiliateConversion::query()->sum('commission_minor'))->toBe(0)
            ->and((int) AffiliateConversion::query()->sum('value_minor'))->toBe(0);

        if ($payout !== null) {
            expect($payout->refresh()->total_minor)->toBe(600)
                ->and($payout->status->equals(CompletedPayout::class))->toBeTrue()
                ->and(AffiliateConversion::query()->findOrFail($first->id)->status->equals(PaidConversion::class))->toBeTrue()
                ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->where('currency', 'MYR')->where('payer_reference', $payout->payer_reference)->sole()->available_minor)->toBe(-600);
        }
    });
})->with(['refund before settlement' => [false], 'refund after verified settlement' => [true]]);

test('verified service posting defers without financial evidence and replays the accepted dated tier after rates change', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $affiliate = createTestAffiliate(['code' => 'VERIFIED-FX-TIER', 'currency' => 'MYR']);
        $program = AffiliateProgram::query()->create([
            'name' => 'Financial service tier',
            'slug' => 'financial-service-' . Str::uuid(),
            'status' => 'active',
            'commission_type' => 'percentage',
            'default_commission_rate_basis_points' => 1500,
            'currency' => 'MYR',
            'cookie_lifetime_days' => 30,
        ]);
        $at = CarbonImmutable::now()->subMinute()->startOfSecond();
        $touch = $at->subMinutes(5);

        AffiliateProgramMembership::query()->create([
            'affiliate_id' => $affiliate->id,
            'program_id' => $program->id,
            'status' => 'approved',
            'applied_at' => $touch,
            'approved_at' => $touch,
        ]);

        $attribution = AffiliateAttribution::query()->create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'affiliate_program_id' => $program->id,
            'subject_type' => 'service',
            'subject_key' => 'financial-service',
            'cookie_value' => 'financial-service-' . Str::uuid(),
            'cart_instance' => 'default',
            'last_referred_at' => $touch,
        ]);

        AffiliateVolumeTier::query()->create([
            'program_id' => $program->id,
            'name' => 'Approved cross-currency tier',
            'min_volume_minor' => 30000,
            'commission_rate_basis_points' => 2500,
            'currency' => 'MYR',
            'period' => 'monthly',
        ]);

        AffiliateConversion::query()->create([
            'affiliate_id' => $affiliate->id,
            'affiliate_code' => $affiliate->code,
            'affiliate_program_id' => $program->id,
            'external_reference' => 'prior-usd-volume',
            'value_minor' => 10000,
            'subtotal_minor' => 10000,
            'commission_minor' => 0,
            'commission_currency' => 'USD',
            'status' => ApprovedConversion::class,
            'occurred_at' => $at,
        ]);

        $event = new VerifiedMerchantEvent(
            'pos',
            'financial-event-1',
            'financial-merchant',
            'financial-payment',
            'installment_paid',
            4000,
            'MYR',
            $at,
            $touch,
            invoiceAllocation: new VerifiedInvoiceAllocation('financial-invoice', 'financial-line', 'financial-payment', 4000, 4000, 10000),
            engineAttributionId: $attribution->id,
        );
        $verifier = Mockery::mock(MerchantEventEvidenceVerifier::class);
        $verifier->shouldReceive('verify')->with('financial-merchant', 'financial-payment', 'installment_paid')->times(3)->andReturn($event);
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);
        $approval = Mockery::mock(VerifiedServiceAuthorization::class);
        $approval->shouldReceive('approvalReference')->with($event, 'engine')->andReturn('approved-financial-service-policy');
        app()->instance(VerifiedServiceAuthorization::class, $approval);

        $posting = app(VerifiedServicePosting::class);

        expect(fn () => $posting->postVerifiedService('financial-merchant', 'financial-payment', 'installment_paid'))->toThrow(FinancialValuationUnavailable::class)
            ->and(AffiliateConversion::query()->count())->toBe(1)
            ->and(MerchantEventPosting::query()->count())->toBe(0)
            ->and(AffiliateBalance::query()->count())->toBe(0);

        $rates = Mockery::mock(FinancialRevenueRateProvider::class);
        $rates->shouldReceive('rate')->with('USD', 'MYR', $at, null)->once()->andReturn('4');
        app()->instance(FinancialRevenueRateProvider::class, $rates);

        $first = $posting->postVerifiedService('financial-merchant', 'financial-payment', 'installment_paid');

        expect($first->commissionMinor)->toBe(1000)
            ->and(AffiliateConversion::query()->count())->toBe(2)
            ->and(MerchantEventPosting::query()->count())->toBe(1);

        $changedRates = Mockery::mock(FinancialRevenueRateProvider::class);
        $changedRates->shouldNotReceive('rate');
        app()->instance(FinancialRevenueRateProvider::class, $changedRates);
        $program->update(['default_commission_rate_basis_points' => 9000]);

        expect($posting->postVerifiedService('financial-merchant', 'financial-payment', 'installment_paid')->id)->toBe($first->id);

        $refund = new VerifiedMerchantCorrection('pos', 'financial-refund-event', 'pos', 'financial-event-1', 'financial-merchant', 'financial-payment', 'installment_paid', 'financial-refund', 'adjust', 4000, 3000, 'MYR', CarbonImmutable::now()->startOfSecond());
        $corrections = Mockery::mock(MerchantCorrectionEvidenceVerifier::class);
        $corrections->shouldReceive('verify')->with('financial-merchant', 'financial-payment', 'installment_paid', 'financial-refund', 'adjust')->once()->andReturn($refund);
        app()->instance(MerchantCorrectionEvidenceVerifier::class, $corrections);

        expect($posting->correctVerifiedService('financial-merchant', 'financial-payment', 'installment_paid', 'financial-refund')->commissionMinor)->toBe(-250)
            ->and(AffiliateConversion::query()->count())->toBe(3)
            ->and((int) AffiliateConversion::query()->sum('commission_minor'))->toBe(750);
    });
});
