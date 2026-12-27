<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Steps;

use AIArmada\Checkout\Contracts\CurrencyAwarePaymentRefund;
use AIArmada\Checkout\Contracts\PaymentCompensationInterface;
use AIArmada\Checkout\Data\PaymentAttemptClaim;
use AIArmada\Checkout\Data\PaymentClaimStatus;
use AIArmada\Checkout\Data\PaymentFailureOrigin;
use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Data\StepStatus;
use AIArmada\Checkout\Enums\PaymentAttemptOutcome;
use AIArmada\Checkout\Events\CheckoutPaymentCompleted;
use AIArmada\Checkout\Exceptions\MissingPaymentGatewayException;
use AIArmada\Checkout\Exceptions\PaymentAttemptExecutionException;
use AIArmada\Checkout\Exceptions\PaymentException;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Checkout\Runtime\ProviderAwarePaymentProcessorInterface;
use AIArmada\Checkout\Services\PaymentAttemptManager;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Support\CheckoutTaxSnapshot;
use AIArmada\Checkout\Support\CompositeCartRevalidator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

final class ProcessPaymentStep extends AbstractCheckoutStep
{
    public function __construct(
        private readonly PaymentGatewayResolverInterface $paymentResolver,
        private readonly ?PaymentAttemptManager $attemptManager = null,
        private readonly ?CompositeCartRevalidator $cartRevalidator = null,
    ) {}

    public function getIdentifier(): string
    {
        return 'process_payment';
    }

    public function getName(): string
    {
        return 'Process Payment';
    }

    /**
     * @return array<string>
     */
    public function getDependencies(): array
    {
        return ['calculate_shipping'];
    }

    /**
     * @return array<string, string>
     */
    public function validate(CheckoutSession $session): array
    {
        $errors = [];

        try {
            CheckoutTaxSnapshot::reconcile($session);
        } catch (InvalidArgumentException $e) {
            $errors['tax'] = $e->getMessage();
        }

        if (CompositeCartRevalidator::supports($session)
            && $this->attemptManager()->outcomeClassification($session)->requiresNewAttemptBudget()) {
            $cartErrors = ($this->cartRevalidator ?? app(CompositeCartRevalidator::class))->validate($session);

            if ($cartErrors !== []) {
                return $cartErrors;
            }
        }

        if ($session->grand_total <= 0) {
            return $errors;
        }

        $reconcilableGateway = $this->attemptManager()->reconcilableGateway($session);

        if ($reconcilableGateway === null) {
            $gatewayToValidate = $session->selected_payment_gateway;

            if ($gatewayToValidate !== null) {
                if (! $this->paymentResolver->hasGateway($gatewayToValidate)) {
                    $errors['payment_gateway'] = "Selected payment gateway '{$gatewayToValidate}' is not available";
                }
            } else {
                try {
                    $this->paymentResolver->getDefaultGateway();
                } catch (MissingPaymentGatewayException) {
                    $errors['payment_gateway'] = 'No payment gateway is available';
                }
            }
        }

        return $errors;
    }

    public function handle(CheckoutSession $session): StepResult
    {
        try {
            CheckoutTaxSnapshot::reconcile($session);
        } catch (InvalidArgumentException $e) {
            return $this->failed('Checkout tax snapshot is invalid', ['tax' => $e->getMessage()]);
        }

        if ($session->grand_total <= 0) {
            $paymentData = array_merge($session->payment_data ?? [], [
                'type' => 'free_order',
                'processed_at' => CarbonImmutable::now()->toIso8601String(),
            ]);

            CheckoutSessionStore::persist($session, [
                'payment_data' => $paymentData,
            ]);
            if (! $session->status->is(Processing::class)) {
                CheckoutSessionStore::transitionStatus($session, Processing::class);
            }

            return $this->success('No payment required - free order');
        }

        $selectedGateway = $session->selected_payment_gateway ?? $this->paymentResolver->getDefaultGateway();
        $providerHint = $this->providerHint($session);

        $reconcilableGateway = $this->attemptManager()->reconcilableGateway($session);

        if ($reconcilableGateway !== null) {
            if (! $this->paymentResolver->hasGateway($reconcilableGateway)) {
                return $this->observed('Payment reconciliation requires gateway availability', [
                    'payment_claim' => 'reconciliation',
                    'gateway' => $reconcilableGateway,
                ]);
            }

            $candidateGateway = $reconcilableGateway;

            try {
                $candidateProcessor = $this->paymentResolver->resolve($candidateGateway);
            } catch (Throwable) {
                return $this->observed('Payment reconciliation requires gateway availability', [
                    'payment_claim' => 'reconciliation',
                    'gateway' => $reconcilableGateway,
                ]);
            }

            if (! $candidateProcessor->isAvailable($session)) {
                return $this->observed('Payment reconciliation requires gateway availability', [
                    'payment_claim' => 'reconciliation',
                    'gateway' => $reconcilableGateway,
                ]);
            }

            $newClaimProvider = null;
        } else {
            $candidateGateway = $selectedGateway;
            $candidateProcessor = $this->paymentResolver->resolve($candidateGateway);

            if (! $candidateProcessor->isAvailable($session)) {
                return $this->failed('Selected payment method is not available', [
                    'payment' => 'Payment method not available for this order',
                ]);
            }

            $newClaimProvider = $candidateProcessor instanceof ProviderAwarePaymentProcessorInterface
                ? $candidateProcessor->resolveProvider($providerHint)
                : $providerHint;
        }

        $claim = $this->attemptManager()->claim($session, $selectedGateway, $newClaimProvider);

        if (! $claim->proceeds()) {
            return $this->observed(
                $claim->status === PaymentClaimStatus::Completed
                    ? 'Payment was already completed by another flow'
                    : 'Payment attempt is owned by another flow',
                ['payment_claim' => $claim->status->value],
            );
        }

        $processor = $candidateProcessor;

        try {
            if ($claim->gateway !== $candidateGateway) {
                $processor = $this->paymentResolver->resolve($claim->gateway);

                if (! $processor->isAvailable($session)) {
                    $origin = PaymentFailureOrigin::fromClaim($claim);

                    return $this->failed('Selected payment method is not available', [
                        'payment' => 'Payment method not available for this order',
                    ])->withFailureOrigin($origin)
                        ->withExecutionOrigin($origin);
                }
            }

            if ($claim->request === null) {
                throw PaymentException::incompleteAttemptIdentity((string) $session->getKey(), $claim->number);
            }

            $paymentRequest = PaymentRequest::fromSnapshot($claim->request);

            $result = $processor->createPayment($session, $paymentRequest);

            $recorded = $this->attemptManager()->record($session, $claim, $result);
        } catch (Throwable $e) {
            throw PaymentAttemptExecutionException::during($claim, $e);
        }

        if (! $recorded) {
            $this->voidSupersededPayment($session, $claim, $result);

            return $this->observed('Payment result was superseded by a concurrent update', [
                'payment_claim' => PaymentClaimStatus::Observed->value,
            ]);
        }

        if ($result->requiresRedirect()) {
            return $this->success('Payment initiated - redirect required', [
                'redirect_url' => $result->redirectUrl,
                'payment_id' => $result->paymentId,
            ])->withExecutionOrigin($recorded);
        }

        if ($result->isSuccessful()) {
            event(new CheckoutPaymentCompleted(
                session: $session,
                paymentData: $session->payment_data ?? [],
            ));

            return $this->success('Payment completed', [
                'payment_id' => $result->paymentId,
                'transaction_id' => $result->transactionId,
            ])->withExecutionOrigin($recorded);
        }

        if (! $result->status->isFinal()) {
            return $this->observed($result->message ?? 'Payment outcome is not final', [
                'payment_claim' => PaymentClaimStatus::Observed->value,
                'payment_status' => $result->status->value,
            ]);
        }

        return $this->failed($result->message ?? 'Payment failed', $result->errors)
            ->withFailureOrigin($recorded)
            ->withExecutionOrigin($recorded);
    }

    public function compensate(CheckoutSession $session): StepResult
    {
        $paymentId = $session->payment_id
            ?? data_get($session->payment_data ?? [], 'payment_id');

        if (! is_string($paymentId) || $paymentId === '') {
            $frozenClaim = $this->attemptManager()->frozenIdentity($session);

            if (is_array($frozenClaim)
                && (int) $session->payment_attempts > 0
                && $this->attemptManager()->outcomeClassification($session) === PaymentAttemptOutcome::Reconcile) {
                return $this->observed('Payment compensation requires manual reconciliation', [
                    'operation' => 'reconciliation',
                    'payment_claim' => 'reconciliation',
                    'gateway' => $frozenClaim['gateway'] ?? null,
                    'provider' => $frozenClaim['provider'] ?? null,
                    'attempt' => $frozenClaim['number'] ?? (int) $session->payment_attempts,
                ]);
            }

            return $this->compensated('No payment was created', [
                'operation' => 'payment_compensation',
                'skipped' => true,
            ]);
        }

        $paymentData = $session->payment_data ?? [];
        $frozenClaim = $this->attemptManager()->frozenIdentity($session);
        $gateway = is_array($frozenClaim) && is_string($frozenClaim['gateway'] ?? null) && $frozenClaim['gateway'] !== ''
            ? $frozenClaim['gateway']
            : $session->selected_payment_gateway;
        $provider = $this->attemptManager()->frozenProvider($session) ?? data_get($paymentData, 'provider');
        $paymentStatus = PaymentStatus::tryFrom((string) data_get($paymentData, 'status', PaymentStatus::Pending->value))
            ?? PaymentStatus::Pending;
        $operation = match ($paymentStatus) {
            PaymentStatus::Completed, PaymentStatus::PartiallyRefunded => 'refund',
            PaymentStatus::Refunded, PaymentStatus::Cancelled => 'none',
            default => 'void',
        };

        if ($operation === 'none') {
            return $this->compensated('Payment is already compensated', [
                'operation' => $operation,
                'payment_id' => $paymentId,
                'payment_status' => $paymentStatus->value,
                'skipped' => true,
            ]);
        }

        if ($this->paymentAlreadyCompensated($session, $paymentId)) {
            return $this->compensated('Payment compensation already recorded for this payment', [
                'operation' => $operation,
                'payment_id' => $paymentId,
                'payment_status' => $paymentStatus->value,
                'skipped' => true,
            ]);
        }

        try {
            $processor = $this->paymentResolver->resolve($gateway);

            if (! $processor instanceof PaymentCompensationInterface) {
                if ($operation === 'refund' && ! $this->attemptManager()->hasPendingCompensation($session)) {
                    $reason = 'Checkout compensation';
                    $amount = $paymentData['amount'] ?? $frozenClaim['amount'] ?? $session->grand_total;
                    $amount = is_int($amount) && $amount >= 0 ? $amount : $session->grand_total;
                    $result = $processor->refund($paymentId, $amount, $reason);

                    if ($result->status === PaymentStatus::Refunded) {
                        return $this->compensated(
                            $result->message ?? 'Payment compensated',
                            [
                                'operation' => $operation,
                                'payment_id' => $paymentId,
                                'payment_status' => $result->status->value,
                                'provider' => $result->provider ?? $provider,
                                'gateway_response' => $result->gatewayResponse,
                            ],
                        );
                    }
                }

                return $this->observed('Payment compensation requires manual reconciliation', [
                    'operation' => $operation,
                    'payment_id' => $paymentId,
                    'payment_status' => $paymentStatus->value,
                    'provider' => $provider,
                ]);
            }

            if ($this->attemptManager()->hasPendingCompensation($session)) {
                $result = is_string($provider)
                    && $provider !== ''
                    && $processor instanceof ProviderAwarePaymentProcessorInterface
                    && $provider !== $processor->getIdentifier()
                        ? $processor->checkStatusForProvider($provider, $paymentId)
                        : $processor->checkStatus($paymentId);
            } else {
                $reason = 'Checkout compensation';
                $amount = $paymentData['amount'] ?? $frozenClaim['amount'] ?? $session->grand_total;
                $amount = is_int($amount) && $amount >= 0 ? $amount : $session->grand_total;
                $currency = $frozenClaim['currency'] ?? $paymentData['currency'] ?? $session->currency;
                $result = $operation === 'refund'
                    ? $this->refund($processor, $provider, $paymentId, $amount, $reason, (string) $currency)
                    : $this->void($processor, $provider, $paymentId, $reason);
            }

            if ($result->status === PaymentStatus::Failed && $paymentStatus === PaymentStatus::Failed) {
                return $this->failed(
                    $result->message ?? 'Payment compensation failed',
                    $result->errors,
                );
            }

            $confirmed = $operation === 'refund'
                ? $result->status === PaymentStatus::Refunded
                : $result->status === PaymentStatus::Cancelled;

            if (! $confirmed) {
                return $this->observed('Payment compensation requires reconciliation', [
                    'operation' => $operation,
                    'payment_id' => $paymentId,
                    'payment_status' => $result->status->value,
                    'provider' => $result->provider ?? $provider,
                ]);
            }

            return $this->compensated(
                $result->message ?? 'Payment compensated',
                [
                    'operation' => $operation,
                    'payment_id' => $paymentId,
                    'payment_status' => $result->status->value,
                    'provider' => $result->provider ?? $provider,
                    'gateway_response' => $result->gatewayResponse,
                ],
            );
        } catch (Throwable $e) {
            if ($paymentStatus === PaymentStatus::Failed) {
                return $this->failed('Payment compensation failed', [
                    'payment' => $e->getMessage(),
                ]);
            }

            return $this->observed('Payment compensation requires reconciliation', [
                'operation' => $operation,
                'payment_id' => $paymentId,
                'payment_status' => $paymentStatus->value,
                'provider' => $provider,
            ]);
        }
    }

    /**
     * Check the persisted compensation log for a completed refund/void of
     * this exact payment so repeated compensation runs do not hit the
     * gateway twice. Scoped by payment id on purpose: a retry creates a new
     * payment that must still be compensated.
     */
    private function paymentAlreadyCompensated(CheckoutSession $session, string $paymentId): bool
    {
        foreach ($session->getCompensationLog() as $entry) {
            if (($entry['step_identifier'] ?? null) !== $this->getIdentifier()) {
                continue;
            }

            if (($entry['status'] ?? null) !== StepStatus::RolledBack->value) {
                continue;
            }

            if (($entry['data']['payment_id'] ?? null) !== $paymentId) {
                continue;
            }

            if (in_array($entry['data']['operation'] ?? null, ['refund', 'void'], true)) {
                return true;
            }
        }

        return false;
    }

    private function refund(
        PaymentCompensationInterface $processor,
        mixed $provider,
        string $paymentId,
        int $amount,
        string $reason,
        string $currency,
    ): PaymentResult {
        if ($processor instanceof CurrencyAwarePaymentRefund) {
            return $processor->refundInCurrency($paymentId, $amount, $currency, $reason);
        }

        if (
            is_string($provider)
            && $provider !== ''
            && $processor instanceof ProviderAwarePaymentProcessorInterface
            && $provider !== $processor->getIdentifier()
        ) {
            return $processor->refundForProvider($provider, $paymentId, $amount, $reason);
        }

        return $processor->refund($paymentId, $amount, $reason);
    }

    private function void(
        PaymentCompensationInterface $processor,
        mixed $provider,
        string $paymentId,
        string $reason,
    ): PaymentResult {
        if (
            is_string($provider)
            && $provider !== ''
            && $processor instanceof ProviderAwarePaymentProcessorInterface
            && $provider !== $processor->getIdentifier()
        ) {
            return $processor->voidPaymentForProvider($provider, $paymentId, $reason);
        }

        return $processor->voidPayment($paymentId, $reason);
    }

    /**
     * The mutable provider hint the host set for the next attempt. Only a
     * brand-new generation consults it; recovery keeps the frozen provider.
     */
    private function providerHint(CheckoutSession $session): ?string
    {
        $provider = data_get($session->payment_data ?? [], 'provider');

        if (! is_string($provider)) {
            return null;
        }

        $provider = mb_trim($provider);

        return $provider !== '' ? $provider : null;
    }

    /**
     * Void a payment this run created after another flow already owns the
     * outcome. The void is tied to the losing attempt's processor and
     * provider, never to the winning payment, and is skipped when the
     * persisted payment is this same charge (the winner may still settle it)
     * or when an unknown winner is mid-flight.
     */
    private function voidSupersededPayment(CheckoutSession $session, PaymentAttemptClaim $claim, PaymentResult $result): void
    {
        $paymentId = $result->paymentId;

        if (! is_string($paymentId) || $paymentId === '') {
            return;
        }

        $persisted = $session->payment_id;

        if (is_string($persisted) && $persisted !== '') {
            if ($persisted === $paymentId) {
                return;
            }
        } elseif ($session->status->is(Completed::class) || $session->status->is(AwaitingPayment::class)) {
            return;
        }

        try {
            $processor = $this->paymentResolver->resolve($claim->gateway);

            if (! $processor instanceof PaymentCompensationInterface) {
                return;
            }

            $provider = $result->provider ?? $claim->provider;
            $reason = 'Superseded by a concurrent checkout update';

            if (
                is_string($provider)
                && $provider !== ''
                && $processor instanceof ProviderAwarePaymentProcessorInterface
                && $provider !== $processor->getIdentifier()
            ) {
                $processor->voidPaymentForProvider($provider, $paymentId, $reason);

                return;
            }

            $processor->voidPayment($paymentId, $reason);
        } catch (Throwable $e) {
            Log::warning('Checkout failed to void a superseded payment', [
                'session_id' => $session->getKey(),
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function attemptManager(): PaymentAttemptManager
    {
        return $this->attemptManager ?? app(PaymentAttemptManager::class);
    }
}
