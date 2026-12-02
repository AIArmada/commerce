<?php

declare(strict_types=1);

use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Enums\PaymentAttemptOutcome;
use AIArmada\Checkout\Exceptions\PaymentException;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Checkout\Runtime\PaymentProcessorInterface;
use AIArmada\Checkout\Services\PaymentAttemptManager;
use AIArmada\Checkout\States\PaymentFailed;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Steps\ProcessPaymentStep;

use function Pest\Laravel\mock;

it('claims each attempt once and enforces the retry limit', function (): void {
    config()->set('checkout.payment.retry_limit', 1);

    $processor = mock(PaymentProcessorInterface::class);
    $processor->shouldReceive('getIdentifier')->andReturn('chip');
    $processor->shouldReceive('isAvailable')->twice()->andReturnTrue();
    $processor->shouldReceive('createPayment')
        ->once()
        ->andReturn(PaymentResult::failed('Declined'));

    $resolver = mock(PaymentGatewayResolverInterface::class);
    $resolver->shouldReceive('resolve')->with('chip')->andReturn($processor);

    $session = CheckoutSession::forceCreate([
        'cart_id' => 'payment-attempt-race',
        'status' => Processing::class,
        'selected_payment_gateway' => 'chip',
        'grand_total' => 1000,
        'currency' => 'MYR',
    ]);
    $staleSession = $session->fresh();

    $step = new ProcessPaymentStep($resolver);
    $firstResult = $step->handle($session);

    expect($firstResult->isSuccessful())->toBeFalse()
        ->and($session->fresh()->payment_attempts)->toBe(1)
        ->and($session->fresh()->status)->toBeInstanceOf(PaymentFailed::class);

    expect(fn (): mixed => $step->handle($staleSession))
        ->toThrow(PaymentException::class, 'Payment retry limit exceeded');

    expect($session->fresh()->payment_attempts)->toBe(1);
});

it('does not authorize a replacement charge from an unrecognized attempt outcome', function (array $outcome): void {
    $session = CheckoutSession::forceCreate([
        'cart_id' => 'invalid-payment-outcome',
        'status' => Processing::class,
        'selected_payment_gateway' => 'chip',
        'payment_attempts' => 1,
        'payment_data' => [
            'payment_attempt' => ['number' => 1, 'gateway' => 'chip'],
            'payment_attempt_outcome' => ['number' => 1, ...$outcome],
        ],
    ]);

    $manager = app(PaymentAttemptManager::class);

    expect($manager->outcomeClassification($session))->toBe(PaymentAttemptOutcome::Reconcile)
        ->and($manager->outcomeClassification($session)->requiresNewAttemptBudget())->toBeFalse();

    $manager->claim($session, 'chip');

    expect($session->fresh()->payment_attempts)->toBe(1);
})->with([
    'missing status' => [[]],
    'unknown status' => [['status' => 'unrecognized']],
    'non-string status' => [['status' => ['failed']]],
    'invalid uncertainty flag' => [['status' => 'failed', 'uncertain' => 'true']],
]);
