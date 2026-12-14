<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Actions\ResolvePhysicalServiceEvidence;
use AIArmada\Affiliates\Features\Attribution\Api\PhysicalServiceAttributionEvidence;
use AIArmada\Affiliates\Features\Attribution\Api\PhysicalServiceAttributionEvidenceReader;
use AIArmada\Affiliates\Features\Attribution\Api\PhysicalServicePaymentEvidence;
use AIArmada\Affiliates\Features\Attribution\Api\PhysicalServicePaymentEvidenceReader;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedInvoiceAllocation;
use Carbon\CarbonImmutable;

it('reconciles physical service payment and independent attribution evidence without trusting a reported claim', function (string $channel): void {
    $at = CarbonImmutable::now()->subMinute();
    $allocation = new VerifiedInvoiceAllocation('invoice-1', 'line-1', 'allocation-1', 5000, 4000, 10000);
    $payment = null;
    $touch = null;
    $payments = Mockery::mock(PhysicalServicePaymentEvidenceReader::class);
    $payments->shouldReceive('read')->with('merchant-1', 'payment-1', 'installment_paid')->andReturnUsing(function () use (&$payment): ?PhysicalServicePaymentEvidence {
        return $payment;
    });
    $attributions = Mockery::mock(PhysicalServiceAttributionEvidenceReader::class);
    $attributions->shouldReceive('read')->with('merchant-1', 'payment-1', 'installment_paid')->andReturnUsing(function () use (&$touch): ?PhysicalServiceAttributionEvidence {
        return $touch;
    });
    $verifier = new ResolvePhysicalServiceEvidence($payments, $attributions);

    $makePayment = static fn (bool $settled = true, string $scope = 'merchant-1', int $eligible = 4000, ?VerifiedInvoiceAllocation $item = null): PhysicalServicePaymentEvidence => new PhysicalServicePaymentEvidence(
        'pos-provider',
        'allocation-event-1',
        $scope,
        'payment-1',
        'installment_paid',
        5000,
        $eligible,
        'MYR',
        $at,
        'provider-record-1',
        $settled,
        $item,
    );
    $makeTouch = static fn (bool $verified = true, string $scope = 'merchant-1', ?string $confirmation = 'customer-confirmation-1', ?string $evidence = 'independent-attribution-1'): PhysicalServiceAttributionEvidence => new PhysicalServiceAttributionEvidence(
        $scope,
        'payment-1',
        'installment_paid',
        $channel,
        $evidence ?? '',
        $verified,
        $at->subMinute(),
        'canonical-attribution-1',
        customerConfirmationReference: $confirmation,
    );

    expect($verifier->verify('merchant-1', 'payment-1', 'installment_paid'))->toBeNull();
    $touch = $makeTouch();

    foreach ([$makePayment(false, item: $allocation), $makePayment(scope: 'other-merchant', item: $allocation), $makePayment(eligible: 6000, item: $allocation), $makePayment()] as $invalidPayment) {
        $payment = $invalidPayment;
        expect($verifier->verify('merchant-1', 'payment-1', 'installment_paid'))->toBeNull();
    }

    $payment = $makePayment(item: $allocation);

    foreach ([$makeTouch(false), $makeTouch(scope: 'other-merchant'), $makeTouch(evidence: 'provider-record-1')] as $invalidTouch) {
        $touch = $invalidTouch;
        expect($verifier->verify('merchant-1', 'payment-1', 'installment_paid'))->toBeNull();
    }

    if ($channel === 'qr') {
        $touch = $makeTouch(confirmation: null);
        expect($verifier->verify('merchant-1', 'payment-1', 'installment_paid'))->toBeNull();
    }

    $touch = $makeTouch();
    $event = $verifier->verify('merchant-1', 'payment-1', 'installment_paid');
    expect($event)->not->toBeNull()
        ->and($event?->revenueMinor)->toBe(4000)
        ->and($event?->invoiceAllocation?->paidMinor)->toBe(5000)
        ->and($event?->engineAttributionId)->toBe('canonical-attribution-1')
        ->and($verifier->verify('merchant-1', 'payment-1', 'installment_paid')?->identityTermsHash())->toBe($event?->identityTermsHash());
})->with(['pos', 'invoice', 'manual', 'qr']);
