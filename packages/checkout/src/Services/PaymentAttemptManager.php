<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Services;

use AIArmada\Checkout\Data\PaymentAttemptClaim;
use AIArmada\Checkout\Data\PaymentCallbackOwnership;
use AIArmada\Checkout\Data\PaymentFailureOperation;
use AIArmada\Checkout\Data\PaymentFailureOrigin;
use AIArmada\Checkout\Data\PaymentResult;
use AIArmada\Checkout\Data\PaymentStatus;
use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Data\StepStatus;
use AIArmada\Checkout\Enums\PaymentAttemptOutcome;
use AIArmada\Checkout\Exceptions\InvalidCheckoutStateException;
use AIArmada\Checkout\Exceptions\PaymentException;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\States\AwaitingPayment;
use AIArmada\Checkout\States\Cancelled;
use AIArmada\Checkout\States\Completed;
use AIArmada\Checkout\States\PaymentFailed;
use AIArmada\Checkout\States\PaymentProcessing;
use AIArmada\Checkout\States\Processing;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\Checkout\Support\PaymentRequestBuilder;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

final class PaymentAttemptManager
{
    public function __construct(
        private readonly ?PaymentRequestBuilder $requestBuilder = null,
    ) {}

    public function claim(CheckoutSession $session, string $gateway, ?string $provider = null): PaymentAttemptClaim
    {
        return $session->getConnection()->transaction(function () use ($session, $gateway, $provider): PaymentAttemptClaim {
            $this->lockAndRefresh($session);

            if ($session->status->is(Completed::class)) {
                return PaymentAttemptClaim::completed();
            }

            if ($session->status->isTerminal()) {
                return PaymentAttemptClaim::rejected();
            }

            if ($this->hasPendingCompensation($session)) {
                return PaymentAttemptClaim::observed();
            }

            $classification = $this->outcomeClassification($session);

            if ($classification === PaymentAttemptOutcome::Recorded) {
                return PaymentAttemptClaim::observed();
            }

            if ($classification === PaymentAttemptOutcome::Reconcile) {
                $claim = data_get($session->payment_data ?? [], 'payment_attempt');

                if ($this->retryRequestedFor($session) === (int) $session->payment_attempts
                    && is_array($claim)
                ) {
                    return $this->adopt($session, $claim);
                }

                return PaymentAttemptClaim::observed();
            }

            return $this->claimNewAttempt($session, $gateway, $provider);
        });
    }

    public function hasPendingCompensation(CheckoutSession $session): bool
    {
        return $this->currentCompensationStatus($session) === StepStatus::Processing;
    }

    public function hasConfirmedCompensation(CheckoutSession $session): bool
    {
        return $this->currentCompensationStatus($session) === StepStatus::RolledBack;
    }

    private function currentCompensationStatus(CheckoutSession $session): ?StepStatus
    {
        $paymentId = $session->payment_id ?? data_get($session->payment_data ?? [], 'payment_id');

        if (! is_string($paymentId) || $paymentId === '') {
            return null;
        }

        foreach (array_reverse($session->getCompensationLog()) as $entry) {
            if (($entry['step_identifier'] ?? null) !== 'process_payment'
                || ($entry['data']['payment_id'] ?? null) !== $paymentId
                || ! in_array($entry['data']['operation'] ?? null, ['refund', 'void'], true)
            ) {
                continue;
            }

            $status = $entry['status'] ?? null;

            return is_string($status) ? StepStatus::tryFrom($status) : null;
        }

        return null;
    }

    /**
     * The frozen identity of the current attempt generation's claim, or null
     * when no claim is recorded for that generation.
     *
     * @return array<string, mixed>|null
     */
    public function frozenIdentity(CheckoutSession $session): ?array
    {
        $claim = data_get($session->payment_data ?? [], 'payment_attempt');

        if (! is_array($claim) || (int) ($claim['number'] ?? 0) !== (int) $session->payment_attempts) {
            return null;
        }

        return $claim;
    }

    public function reconcilableGateway(CheckoutSession $session): ?string
    {
        if ($this->outcomeClassification($session) !== PaymentAttemptOutcome::Reconcile) {
            return null;
        }

        $gateway = $this->frozenIdentity($session)['gateway'] ?? null;

        return is_string($gateway) && $gateway !== '' ? $gateway : null;
    }

    public function currentAttemptGateway(CheckoutSession $session): ?string
    {
        $frozen = $this->frozenIdentity($session)['gateway'] ?? null;

        if (is_string($frozen) && $frozen !== '') {
            return $frozen;
        }

        $selected = $session->selected_payment_gateway;

        return is_string($selected) && $selected !== '' ? $selected : null;
    }

    public function frozenProvider(CheckoutSession $session): ?string
    {
        $provider = $this->frozenIdentity($session)['provider'] ?? null;

        if (is_string($provider) && $provider !== '') {
            return $provider;
        }

        $recorded = data_get($session->payment_data ?? [], 'provider');

        return is_string($recorded) && $recorded !== '' ? $recorded : null;
    }

    public function outcomeClassification(CheckoutSession $session): PaymentAttemptOutcome
    {
        $attempts = (int) $session->payment_attempts;

        if ($attempts === 0) {
            return PaymentAttemptOutcome::NewGeneration;
        }

        if ($this->hasConfirmedCompensation($session)) {
            return PaymentAttemptOutcome::DefinitiveFailure;
        }

        $paymentData = $session->payment_data ?? [];
        $claim = data_get($paymentData, 'payment_attempt');
        $outcome = data_get($paymentData, 'payment_attempt_outcome');

        $claimNumber = is_array($claim) ? (int) ($claim['number'] ?? 0) : 0;
        $outcomeNumber = is_array($outcome) ? (int) ($outcome['number'] ?? 0) : 0;

        if ($claimNumber !== $attempts) {
            return PaymentAttemptOutcome::NewGeneration;
        }

        if ($outcomeNumber !== $attempts) {
            return PaymentAttemptOutcome::Reconcile;
        }

        if (($outcome['uncertain'] ?? false) !== false) {
            return PaymentAttemptOutcome::Reconcile;
        }

        $status = is_string($outcome['status'] ?? null) ? PaymentStatus::tryFrom($outcome['status']) : null;

        if ($status === null) {
            return PaymentAttemptOutcome::Reconcile;
        }

        if (in_array($status, [PaymentStatus::Failed, PaymentStatus::Cancelled], true)) {
            return PaymentAttemptOutcome::DefinitiveFailure;
        }

        return PaymentAttemptOutcome::Recorded;
    }

    public function classifyCallbackOwnership(
        CheckoutSession $session,
        ?int $attempt,
        ?string $gateway,
        ?string $provider,
        ?string $paymentId,
        bool $allowMissingPaymentIdentity = false,
    ): PaymentCallbackOwnership {
        $attempts = (int) $session->payment_attempts;

        if ($attempts === 0) {
            $currentPaymentId = $session->payment_id;

            if (is_string($currentPaymentId) && $currentPaymentId !== ''
                && is_string($paymentId) && $paymentId !== ''
                && $currentPaymentId !== $paymentId) {
                return PaymentCallbackOwnership::unverifiable('Payment identity mismatch', null, $paymentId);
            }

            return PaymentCallbackOwnership::owned(null, $paymentId);
        }

        $claim = $this->frozenIdentity($session);

        if (! is_array($claim)) {
            return PaymentCallbackOwnership::unverifiable(
                'Payment attempt identity is not established',
                $attempt,
                $paymentId,
            );
        }

        if ($attempt !== null && $attempt !== $attempts) {
            return PaymentCallbackOwnership::superseded(
                'Payment belongs to a superseded payment attempt',
                $attempt,
                $paymentId,
            );
        }

        $claimGateway = is_string($claim['gateway'] ?? null) ? $claim['gateway'] : null;
        $currentPaymentId = $this->currentAttemptPaymentId($session);

        if ($currentPaymentId !== null) {
            if (is_string($paymentId) && $paymentId !== '' && $paymentId === $currentPaymentId) {
            } elseif (is_string($paymentId) && $paymentId !== '') {
                return PaymentCallbackOwnership::superseded(
                    'Payment identity mismatch',
                    $attempt,
                    $paymentId,
                );
            } elseif (! $allowMissingPaymentIdentity) {
                return PaymentCallbackOwnership::unverifiable('Payment identity is missing', $attempt, null);
            }
        }

        if (is_string($gateway) && $gateway !== '' && $claimGateway !== null && $gateway !== $claimGateway) {
            return PaymentCallbackOwnership::unverifiable('Payment gateway mismatch', $attempt, $paymentId);
        }

        $currentProvider = $this->currentAttemptProvider($session, $claim);

        if (is_string($provider) && $provider !== '' && $currentProvider !== null && $provider !== $currentProvider) {
            return PaymentCallbackOwnership::unverifiable('Payment provider mismatch', $attempt, $paymentId);
        }

        if ($currentPaymentId !== null) {
            return PaymentCallbackOwnership::owned($attempts, $currentPaymentId);
        }

        if ($attempt !== $attempts) {
            return PaymentCallbackOwnership::unverifiable(
                'Payment attempt generation is missing',
                $attempt,
                $paymentId,
            );
        }

        return PaymentCallbackOwnership::owned($attempts, $paymentId);
    }

    public function recordVerifiedOutcome(CheckoutSession $session, PaymentResult $result): void
    {
        $this->transactionally($session, function () use ($session, $result): void {
            $this->lockAndRefresh($session);

            $attempts = (int) $session->payment_attempts;
            $claim = $this->frozenIdentity($session);

            if ($attempts === 0 || ! is_array($claim)) {
                return;
            }

            $paymentData = $session->payment_data ?? [];
            $this->bumpAttemptRevision($paymentData);
            $paymentData['payment_attempt_outcome'] = $this->outcomeRecord(
                $attempts,
                $result,
                is_string($claim['provider'] ?? null) ? $claim['provider'] : null,
            );

            CheckoutSessionStore::persist($session, ['payment_data' => $paymentData]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function outcomeRecord(int $number, PaymentResult $result, ?string $fallbackProvider = null): array
    {
        return [
            'number' => $number,
            'status' => $result->status->value,
            'uncertain' => $result->uncertain,
            'definitive' => $result->status->isFinal(),
            'payment_id' => $result->paymentId,
            'provider' => $result->provider ?? $fallbackProvider,
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
        ];
    }

    /**
     * Keep a paid receipt from a superseded generation as attempt-specific
     * reconciliation evidence. This never touches the active generation's
     * payment identity, outcome, verification state, or error state.
     *
     * @param  array<string, mixed>  $receipt
     */
    public function recordObsoleteReceipt(CheckoutSession $session, array $receipt): void
    {
        $this->transactionally($session, function () use ($session, $receipt): void {
            $this->lockAndRefresh($session);

            $paymentData = $session->payment_data ?? [];
            $receipts = $paymentData['obsolete_attempt_receipts'] ?? [];
            $receipts = is_array($receipts) ? $receipts : [];

            $receipts[] = array_merge($receipt, [
                'recorded_at' => CarbonImmutable::now()->toIso8601String(),
            ]);

            $paymentData['obsolete_attempt_receipts'] = array_slice($receipts, -10);

            CheckoutSessionStore::persist($session, ['payment_data' => $paymentData]);
        });
    }

    private function currentAttemptPaymentId(CheckoutSession $session): ?string
    {
        $outcome = data_get($session->payment_data ?? [], 'payment_attempt_outcome');

        if (! is_array($outcome) || (int) ($outcome['number'] ?? 0) !== (int) $session->payment_attempts) {
            return null;
        }

        $paymentId = $outcome['payment_id'] ?? null;

        return is_string($paymentId) && $paymentId !== '' ? $paymentId : null;
    }

    /**
     * @param  array<string, mixed>  $claim
     */
    private function currentAttemptProvider(CheckoutSession $session, array $claim): ?string
    {
        $provider = $claim['provider'] ?? null;

        if (is_string($provider) && $provider !== '') {
            return $provider;
        }

        $outcome = data_get($session->payment_data ?? [], 'payment_attempt_outcome');

        if (! is_array($outcome) || (int) ($outcome['number'] ?? 0) !== (int) $session->payment_attempts) {
            return null;
        }

        $provider = $outcome['provider'] ?? null;

        return is_string($provider) && $provider !== '' ? $provider : null;
    }

    public function recordDefinitiveFailure(CheckoutSession $session, ?string $paymentId = null): ?PaymentFailureOrigin
    {
        return $session->getConnection()->transaction(function () use ($session, $paymentId): ?PaymentFailureOrigin {
            $this->lockAndRefresh($session);

            $attempts = (int) $session->payment_attempts;

            if ($attempts === 0) {
                return null;
            }

            $paymentData = $session->payment_data ?? [];
            $claim = data_get($paymentData, 'payment_attempt');
            $claimNumber = is_array($claim) ? (int) ($claim['number'] ?? 0) : 0;

            if ($claimNumber !== $attempts) {
                return null;
            }

            $outcome = data_get($paymentData, 'payment_attempt_outcome');
            $outcomeNumber = is_array($outcome) ? (int) ($outcome['number'] ?? 0) : 0;

            if ($outcomeNumber > $attempts) {
                return null;
            }

            $evidencePaymentId = $paymentId
                ?? (is_array($outcome) && is_string($outcome['payment_id'] ?? null) ? $outcome['payment_id'] : null);

            $revision = $this->bumpAttemptRevision($paymentData);

            $paymentData['payment_attempt_outcome'] = [
                'number' => $attempts,
                'status' => PaymentStatus::Failed->value,
                'uncertain' => false,
                'definitive' => true,
                'payment_id' => $evidencePaymentId,
                'provider' => is_array($claim)
                    ? ($claim['provider'] ?? (is_string($paymentData['provider'] ?? null) ? $paymentData['provider'] : null))
                    : null,
                'recorded_at' => CarbonImmutable::now()->toIso8601String(),
            ];

            CheckoutSessionStore::persist($session, ['payment_data' => $paymentData]);

            return new PaymentFailureOrigin($attempts, $revision, claimed: true);
        });
    }

    public function beginFailureOperation(CheckoutSession $session, PaymentFailureOrigin $origin): ?PaymentFailureOperation
    {
        return $this->transactionally($session, function () use ($session, $origin): ?PaymentFailureOperation {
            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return null;
            }

            $attempts = (int) $locked->payment_attempts;

            if ($attempts !== $origin->attempts
                || $this->attemptRevision($locked) !== $origin->revision
                || $origin->claimed !== ($origin->attempts > 0)
            ) {
                return null;
            }

            if ($locked->status->is(Completed::class) || $locked->status->is(Cancelled::class)) {
                return null;
            }

            if ($locked->status->is(AwaitingPayment::class)
                && $attempts > 0
                && $this->outcomeClassification($locked) !== PaymentAttemptOutcome::DefinitiveFailure
            ) {
                return null;
            }

            $frozen = $this->frozenIdentity($locked);

            if ($attempts > 0 && ! is_array($frozen)) {
                return null;
            }

            if ($locked->status->isTerminal() && ! $locked->status->is(PaymentFailed::class)) {
                return null;
            }

            $paymentData = $locked->payment_data ?? [];
            $existing = data_get($paymentData, 'payment_failure_operation');

            if (is_array($existing) && (int) ($existing['attempts'] ?? -1) === $attempts) {
                return null;
            }

            $paymentId = $locked->payment_id;

            if (! is_string($paymentId) || $paymentId === '') {
                $recorded = data_get($paymentData, 'payment_id');
                $paymentId = is_string($recorded) && $recorded !== '' ? $recorded : null;
            }

            $paymentStatus = data_get($paymentData, 'status');
            $paymentStatus = is_string($paymentStatus) && PaymentStatus::tryFrom($paymentStatus) !== null
                ? $paymentStatus
                : null;

            $operation = new PaymentFailureOperation(
                token: (string) Str::uuid(),
                attempts: $attempts,
                revision: $origin->revision,
                attempt: $origin->claimed ? $attempts : null,
                paymentId: $paymentId,
                gateway: $this->currentAttemptGateway($locked),
                provider: $this->frozenProvider($locked),
                paymentStatus: $paymentStatus,
                amount: (int) ($frozen['amount'] ?? $locked->grand_total),
                currency: is_string($frozen['currency'] ?? null)
                    ? $frozen['currency']
                    : (is_string($locked->currency) ? $locked->currency : null),
                startedAt: CarbonImmutable::now()->toIso8601String(),
            );

            $paymentData['payment_failure_operation'] = $operation->toRecord();
            CheckoutSessionStore::persist($locked, ['payment_data' => $paymentData]);

            if ($origin->claimed) {
                CheckoutSessionStore::syncFromLocked($session, $locked);
            } else {
                $session->setAttribute('payment_data', $paymentData);
                $session->syncOriginalAttribute('payment_data');
            }

            return $operation;
        });
    }

    public function captureFailureOrigin(CheckoutSession $session, ?int $attemptNumber = null): PaymentFailureOrigin
    {
        return $this->transactionally($session, function () use ($session, $attemptNumber): PaymentFailureOrigin {
            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return PaymentFailureOrigin::preClaim();
            }

            $attempts = (int) $locked->payment_attempts;

            if ($attemptNumber !== null && $attemptNumber !== $attempts) {
                return new PaymentFailureOrigin($attemptNumber, 0, claimed: true);
            }

            return new PaymentFailureOrigin(
                $attempts,
                $this->attemptRevision($locked),
                claimed: $attempts > 0,
            );
        });
    }

    public function failureOperationStillAuthorized(
        CheckoutSession $session,
        PaymentFailureOperation $operation,
    ): bool {
        return $this->transactionally($session, function () use ($session, $operation): bool {
            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

            return $locked !== null && $this->failureOperationOwned($locked, $operation);
        });
    }

    public function recordFailureCompensationIfOwned(
        CheckoutSession $session,
        PaymentFailureOperation $operation,
        string $stepIdentifier,
        StepResult $result,
    ): bool {
        return $this->transactionally($session, function () use ($session, $operation, $stepIdentifier, $result): bool {
            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return false;
            }

            if (! $this->failureOperationOwned($locked, $operation)) {
                $this->recordSupersededCompensationEvidence($locked, $operation, $stepIdentifier, $result);

                return false;
            }

            CheckoutSessionStore::recordCompensation($locked, $stepIdentifier, $result);

            if ($result->isCompensated()) {
                CheckoutSessionStore::setStepState($locked, $stepIdentifier, StepStatus::RolledBack);
            }

            return true;
        });
    }

    public function finishFailureOperationIfOwned(
        CheckoutSession $session,
        PaymentFailureOperation $operation,
        string $message,
    ): bool {
        return $this->transactionally($session, function () use ($session, $operation, $message): bool {
            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                return false;
            }

            if (! $this->failureOperationOwned($locked, $operation)) {
                return false;
            }

            if (! $locked->status->isTerminal() && ! $locked->status->is(PaymentFailed::class)) {
                CheckoutSessionStore::transitionStatus($locked, PaymentFailed::class);
            }

            $paymentData = $locked->payment_data ?? [];
            $record = data_get($paymentData, 'payment_failure_operation');
            $record = is_array($record) ? $record : $operation->toRecord();
            $record['status'] = 'completed';
            $record['finished_at'] = CarbonImmutable::now()->toIso8601String();
            $paymentData['payment_failure_operation'] = $record;

            CheckoutSessionStore::persist($locked, [
                'payment_data' => $paymentData,
                'error_message' => $message,
            ]);

            CheckoutSessionStore::syncFromLocked($session, $locked);

            return true;
        });
    }

    private function failureOperationOwned(CheckoutSession $session, PaymentFailureOperation $operation): bool
    {
        $current = data_get($session->payment_data ?? [], 'payment_failure_operation');

        if (! is_array($current)) {
            return false;
        }

        if (! hash_equals((string) ($current['token'] ?? ''), $operation->token)) {
            return false;
        }

        if ((int) ($current['attempts'] ?? -1) !== $operation->attempts) {
            return false;
        }

        if ((int) $session->payment_attempts !== $operation->attempts) {
            return false;
        }

        if ($this->attemptRevision($session) !== $operation->revision) {
            return false;
        }

        if ($session->status->is(Completed::class) || $session->status->is(Cancelled::class)) {
            return false;
        }

        if ($session->status->is(AwaitingPayment::class)
            && $operation->attempts > 0
            && $this->outcomeClassification($session) !== PaymentAttemptOutcome::DefinitiveFailure
        ) {
            return false;
        }

        if ($operation->attempt !== null && (int) $session->payment_attempts !== $operation->attempt) {
            return false;
        }

        return $operation->attempts === 0 || is_array($this->frozenIdentity($session));
    }

    private function recordSupersededCompensationEvidence(
        CheckoutSession $session,
        PaymentFailureOperation $operation,
        string $stepIdentifier,
        StepResult $result,
    ): void {
        $paymentData = $session->payment_data ?? [];
        $evidence = $paymentData['superseded_failure_compensations'] ?? [];
        $evidence = is_array($evidence) ? $evidence : [];

        $evidence[] = [
            'token' => $operation->token,
            'attempts' => $operation->attempts,
            'attempt' => $operation->attempt,
            'step_identifier' => $stepIdentifier,
            'status' => $result->status->value,
            'message' => $result->message,
            'data' => $result->data,
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        $paymentData['superseded_failure_compensations'] = array_slice($evidence, -20);

        CheckoutSessionStore::persist($session, ['payment_data' => $paymentData]);
    }

    public function record(
        CheckoutSession $session,
        PaymentAttemptClaim $claim,
        PaymentResult $result,
    ): ?PaymentFailureOrigin {
        return $session->getConnection()->transaction(function () use ($session, $claim, $result): ?PaymentFailureOrigin {
            $this->lockAndRefresh($session);

            $ownsAttempt = (int) $session->payment_attempts === $claim->number
                && $this->attemptRevision($session) === $claim->revision
                && ($session->status->is(Processing::class) || $session->status->is(PaymentProcessing::class));

            if (! $ownsAttempt) {
                return null;
            }

            $now = CarbonImmutable::now()->toIso8601String();

            $paymentData = array_merge($session->payment_data ?? [], [
                'gateway' => $claim->gateway,
                'provider' => $result->provider ?? $claim->provider ?? $claim->gateway,
                'payment_id' => $result->paymentId,
                'transaction_id' => $result->transactionId,
                'status' => $result->status->value,
                'amount' => $result->amount ?? $claim->amount,
                'currency' => $result->currency,
                'reference' => $claim->reference,
                'gateway_response' => $result->gatewayResponse,
                'processed_at' => $now,
                'payment_attempt_outcome' => $this->outcomeRecord(
                    $claim->number,
                    $result,
                    $claim->provider,
                ),
            ]);

            $revision = $this->bumpAttemptRevision($paymentData);
            $origin = new PaymentFailureOrigin($claim->number, $revision, claimed: true);

            $attributes = [
                'payment_id' => $result->paymentId,
                'payment_data' => $paymentData,
            ];

            if ($result->requiresRedirect()) {
                $attributes['payment_redirect_url'] = $result->redirectUrl;
                CheckoutSessionStore::persistAndTransition($session, $attributes, AwaitingPayment::class);

                return $origin;
            }

            if ($result->isSuccessful()) {
                CheckoutSessionStore::persistAndTransition($session, $attributes, Processing::class);

                return $origin;
            }

            if ($result->status->isFinal()) {
                CheckoutSessionStore::persistAndTransition($session, $attributes, PaymentFailed::class);
            } else {
                CheckoutSessionStore::persist($session, $attributes);
            }

            return $origin;
        });
    }

    public function beginStepIfOwned(
        CheckoutSession $session,
        string $stepIdentifier,
        PaymentFailureOrigin $origin,
    ): bool {
        return $this->transactionally($session, function () use ($session, $stepIdentifier, $origin): bool {
            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

            if ($locked === null
                || ! $this->executionOriginMatches($locked, $origin)
                || $locked->status->isTerminal()
                || $locked->status->is(AwaitingPayment::class)
            ) {
                return false;
            }

            CheckoutSessionStore::beginStep($locked, $stepIdentifier);
            CheckoutSessionStore::syncFromLocked($session, $locked);

            return true;
        });
    }

    public function recordStepStateIfOwned(
        CheckoutSession $session,
        string $stepIdentifier,
        StepStatus $status,
        PaymentFailureOrigin $origin,
    ): bool {
        return $this->transactionally($session, function () use ($session, $stepIdentifier, $status, $origin): bool {
            $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

            if ($locked === null
                || ! $this->mayWriteStepState($locked, $stepIdentifier, $status, $origin)
            ) {
                return false;
            }

            CheckoutSessionStore::setStepState($locked, $stepIdentifier, $status);
            CheckoutSessionStore::syncFromLocked($session, $locked);

            return true;
        });
    }

    public function recordStepFailureIfOwned(
        CheckoutSession $session,
        string $stepIdentifier,
        PaymentFailureOrigin $origin,
    ): bool {
        return $this->recordStepStateIfOwned($session, $stepIdentifier, StepStatus::Failed, $origin);
    }

    private function mayWriteStepState(
        CheckoutSession $session,
        string $stepIdentifier,
        StepStatus $stepStatus,
        PaymentFailureOrigin $origin,
    ): bool {
        if (! $this->executionOriginMatches($session, $origin)) {
            return false;
        }

        if ($session->status->is(AwaitingPayment::class)) {
            return $stepIdentifier === 'process_payment' && $stepStatus === StepStatus::Completed;
        }

        if ($session->status->is(PaymentFailed::class)) {
            return $stepIdentifier === 'process_payment'
                && $stepStatus === StepStatus::Failed
                && $origin->claimed;
        }

        if ($session->status->isTerminal()) {
            return false;
        }

        return true;
    }

    private function executionOriginMatches(CheckoutSession $session, PaymentFailureOrigin $origin): bool
    {
        $attempts = (int) $session->payment_attempts;

        return $attempts === $origin->attempts
            && $this->attemptRevision($session) === $origin->revision
            && $origin->claimed === ($attempts > 0);
    }

    private function claimNewAttempt(CheckoutSession $session, string $gateway, ?string $provider = null): PaymentAttemptClaim
    {
        $retryLimit = max(0, (int) config('checkout.payment.retry_limit', 3));

        $updated = CheckoutSessionStore::incrementAttempt($session, $gateway, $retryLimit);

        if ($updated !== 1) {
            $attempts = (int) ($session->newQuery()
                ->whereKey($session->getKey())
                ->value('payment_attempts') ?? $session->payment_attempts);

            throw PaymentException::retryLimitExceeded($attempts, $retryLimit);
        }

        $number = (int) $session->payment_attempts + 1;

        $session->setAttribute('payment_attempts', $number);
        $session->setAttribute('selected_payment_gateway', $gateway);

        $paymentData = $session->payment_data ?? [];
        unset($paymentData['retry_requested_for_attempt'], $paymentData['payment_failure_operation']);
        $revision = $this->bumpAttemptRevision($paymentData);

        $paymentMethod = data_get($paymentData, 'payment_method');
        $paymentMethod = is_string($paymentMethod) && mb_trim($paymentMethod) !== ''
            ? mb_trim($paymentMethod)
            : null;

        $identity = [
            'number' => $number,
            'gateway' => $gateway,
            'provider' => $this->normalizeProvider($provider) ?? $this->explicitProvider($session),
            'amount' => (int) $session->grand_total,
            'currency' => (string) ($session->currency ?? ''),
            'reference' => CheckoutPaymentReference::forSession($session),
            'idempotency_key' => $this->idempotencyKey($session, $number),
            'payment_method' => $paymentMethod,
            'claimed_at' => CarbonImmutable::now()->toIso8601String(),
            'revision' => $revision,
        ];

        unset(
            $paymentData['payment_id'],
            $paymentData['transaction_id'],
            $paymentData['status'],
            $paymentData['amount'],
            $paymentData['currency'],
            $paymentData['reference'],
            $paymentData['gateway_response'],
            $paymentData['processed_at'],
            $paymentData['verification_status'],
            $paymentData['verified_at'],
            $paymentData['amount_reconciliation'],
            $paymentData['order_reconciliation'],
            $paymentData['reference_reconciliation'],
            $paymentData['free_order_reconciliation'],
            $paymentData['type'],
        );
        $paymentData['gateway'] = $gateway;
        $paymentData['provider'] = $identity['provider'];
        $paymentData['payment_attempt'] = $identity;
        $paymentData['callback_token'] = Str::random(40);
        $paymentData['callback_token_created_at'] = CarbonImmutable::now()->toIso8601String();
        unset($paymentData['callback_token_consumed_at']);

        $session->setAttribute('payment_data', $paymentData);
        $claim = PaymentAttemptClaim::claimed($identity);
        $identity['request'] = $this->requestBuilder()->build($session, $claim)->toSnapshot();
        $paymentData['payment_attempt'] = $identity;

        CheckoutSessionStore::persist($session, [
            'payment_data' => $paymentData,
            'payment_id' => null,
            'payment_redirect_url' => null,
        ]);

        $this->transitionToPaymentProcessing($session);

        return PaymentAttemptClaim::claimed($identity);
    }

    /**
     * @param  array<string, mixed>  $claim
     */
    private function adopt(CheckoutSession $session, array $claim): PaymentAttemptClaim
    {
        $number = is_numeric($claim['number'] ?? null) ? (int) $claim['number'] : 0;

        if ($number <= 0 || $number !== (int) $session->payment_attempts) {
            throw PaymentException::incompleteAttemptIdentity((string) $session->getKey(), $number);
        }

        $gateway = $claim['gateway'] ?? null;
        $reference = $claim['reference'] ?? null;
        $idempotencyKey = $claim['idempotency_key'] ?? null;
        $currency = $claim['currency'] ?? null;
        $request = $claim['request'] ?? null;

        if (! is_string($gateway) || mb_trim($gateway) === ''
            || ! is_numeric($claim['amount'] ?? null)
            || ! is_string($currency) || mb_trim($currency) === ''
            || ! is_string($reference) || mb_trim($reference) === ''
            || ! is_string($idempotencyKey) || mb_trim($idempotencyKey) === ''
            || ! array_key_exists('payment_method', $claim)
            || ! is_string($claim['claimed_at'] ?? null)
            || ! is_array($request) || $request === []
        ) {
            throw PaymentException::incompleteAttemptIdentity((string) $session->getKey(), $number);
        }

        $provider = $claim['provider'] ?? null;
        $paymentMethod = $claim['payment_method'];

        if (($provider !== null && ! is_string($provider))
            || ($paymentMethod !== null && ! is_string($paymentMethod))
        ) {
            throw PaymentException::incompleteAttemptIdentity((string) $session->getKey(), $number);
        }

        $paymentData = $session->payment_data ?? [];
        unset($paymentData['retry_requested_for_attempt'], $paymentData['payment_failure_operation']);
        $revision = $this->bumpAttemptRevision($paymentData);

        $identity = [
            'number' => $number,
            'gateway' => $gateway,
            'provider' => $provider,
            'amount' => (int) $claim['amount'],
            'currency' => $currency,
            'reference' => $reference,
            'idempotency_key' => $idempotencyKey,
            'payment_method' => $paymentMethod,
            'claimed_at' => $claim['claimed_at'],
            'revision' => $revision,
            'request' => $request,
        ];

        $paymentData['payment_attempt'] = $identity;

        if (! is_string($paymentData['callback_token'] ?? null) || $paymentData['callback_token'] === '') {
            throw PaymentException::incompleteAttemptIdentity((string) $session->getKey(), $number);
        }

        CheckoutSessionStore::persist($session, ['payment_data' => $paymentData]);

        $this->transitionToPaymentProcessing($session);

        return PaymentAttemptClaim::adopted($identity);
    }

    private function requestBuilder(): PaymentRequestBuilder
    {
        return $this->requestBuilder ?? app(PaymentRequestBuilder::class);
    }

    private function transitionToPaymentProcessing(CheckoutSession $session): void
    {
        if (! $session->status->is(Processing::class)) {
            CheckoutSessionStore::transitionStatus($session, Processing::class);
        }

        CheckoutSessionStore::transitionStatus($session, PaymentProcessing::class);
    }

    private function explicitProvider(CheckoutSession $session): ?string
    {
        $provider = data_get($session->payment_data ?? [], 'provider');

        return is_string($provider) && $provider !== '' ? $provider : null;
    }

    private function normalizeProvider(?string $provider): ?string
    {
        if (! is_string($provider)) {
            return null;
        }

        $provider = mb_trim($provider);

        return $provider !== '' ? $provider : null;
    }

    private function idempotencyKey(CheckoutSession $session, int $number): string
    {
        return (string) $session->getKey() . ':attempt:' . $number;
    }

    private function retryRequestedFor(CheckoutSession $session): int
    {
        $retryRequested = data_get($session->payment_data ?? [], 'retry_requested_for_attempt');

        return is_numeric($retryRequested) ? (int) $retryRequested : 0;
    }

    private function attemptRevision(CheckoutSession $session): int
    {
        $revision = data_get($session->payment_data ?? [], 'payment_attempt_revision');

        return is_numeric($revision) ? (int) $revision : 0;
    }

    /**
     * @param  array<string, mixed>  $paymentData
     */
    private function bumpAttemptRevision(array &$paymentData): int
    {
        $revision = $paymentData['payment_attempt_revision'] ?? 0;
        $revision = (is_numeric($revision) ? (int) $revision : 0) + 1;
        $paymentData['payment_attempt_revision'] = $revision;

        return $revision;
    }

    /**
     * Run the callback in a transaction, or directly when the caller already
     * owns one. This keeps callback handling free of redundant savepoints
     * while preserving the row-lock atomicity of every guarded write.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    private function transactionally(CheckoutSession $session, Closure $callback): mixed
    {
        $connection = $session->getConnection();

        return $connection->transactionLevel() > 0 ? $callback() : $connection->transaction($callback);
    }

    private function lockAndRefresh(CheckoutSession $session): void
    {
        $locked = $session->newQuery()->whereKey($session->getKey())->lockForUpdate()->first();

        if ($locked === null) {
            throw InvalidCheckoutStateException::sessionNotFound((string) $session->getKey());
        }

        CheckoutSessionStore::syncFromLocked($session, $locked);
        $session->setRelations([]);
    }
}
