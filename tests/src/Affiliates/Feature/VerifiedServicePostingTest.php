<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\MerchantLedger;
use AIArmada\Affiliates\Data\ExternalConversion;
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
use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

test('standalone verified service posting calculates native program commission and binds a single financial route', function (): void {
    OwnerContext::withOwner(null, function (): void {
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
        $verifier->shouldReceive('verify')->with('merchant-1', 'payment-1', 'installment_paid')->times(5)->andReturn($event);
        app()->instance(MerchantEventEvidenceVerifier::class, $verifier);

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

        $first = $posting->postVerifiedService('merchant-1', 'payment-1', 'installment_paid');
        $program->update(['default_commission_rate_basis_points' => 9000]);
        $second = $posting->postVerifiedService('merchant-1', 'payment-1', 'installment_paid');

        expect($first->commissionMinor)->toBe(600)
            ->and($second->id)->toBe($first->id)
            ->and($second->commissionMinor)->toBe(600)
            ->and(AffiliateConversion::query()->count())->toBe(1)
            ->and(MerchantEventPosting::query()->sole()->route)->toBe('engine')
            ->and(MerchantEventPosting::query()->sole()->service_approval_hash)->toBeString();

        $connection = (new AffiliateConversion)->getConnection();
        expect(fn () => $connection->transaction(fn () => app(MerchantEventIdentityClaims::class)->bindPosting($event, 'network', spl_object_id($connection))))->toThrow(MerchantEventIdentityConflict::class)
            ->and(fn () => app(MerchantLedger::class)->postExternalConversion(new ExternalConversion(VerifiedServicePosting::SOURCE, 'merchant-1', 'forged', $affiliate->id, 4000, 'MYR', 'payment-2', 9000, $at)))->toThrow(InvalidArgumentException::class)
            ->and(fn () => AffiliateConversion::query()->sole()->update(['commission_minor' => 9999]))->toThrow(LogicException::class);

        expect(fn () => app(MerchantLedger::class)->adjustPosted(VerifiedServicePosting::SOURCE, 'merchant-1', 'payment-1', 'forged', -1000, -900, 'unverified', 'installment_paid'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $posting->correctVerifiedService('merchant-1', 'payment-1', 'installment_paid', 'refund-1'))->toThrow(InvalidArgumentException::class);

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
    });
});
