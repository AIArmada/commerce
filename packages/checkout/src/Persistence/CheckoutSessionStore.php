<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Persistence;

use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Data\StepStatus;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\States\CheckoutState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class CheckoutSessionStore
{
    /** @param array<string, mixed> $attributes */
    public static function create(array $attributes): CheckoutSession
    {
        $session = new CheckoutSession;
        self::persist($session, $attributes);

        return $session;
    }

    /** @param array<string, mixed> $attributes */
    public static function persist(CheckoutSession $session, array $attributes): void
    {
        if (! $session->forceFill($attributes)->save()) {
            throw new RuntimeException('Checkout session persistence was cancelled.');
        }
    }

    /**
     * Synchronize the caller with an authoritative row without another SELECT.
     * Clear cached casts before syncing originals; otherwise Eloquent can merge
     * the caller's stale state object back over the newly loaded attributes.
     */
    public static function syncFromLocked(CheckoutSession $session, CheckoutSession $locked): void
    {
        $session->setRawAttributes($locked->getAttributes());
        $session->syncOriginal();
    }

    public static function setStepState(CheckoutSession $session, string $identifier, StepStatus $status): void
    {
        $states = $session->step_states ?? [];

        if (($states[$identifier] ?? null) === $status->value) {
            return;
        }

        $states[$identifier] = $status->value;

        self::persist($session, ['step_states' => $states]);
    }

    /**
     * Mark a step started and advance the pipeline pointer in one write.
     */
    public static function beginStep(CheckoutSession $session, string $identifier): void
    {
        $states = $session->step_states ?? [];
        $states[$identifier] = StepStatus::Processing->value;

        self::persist($session, [
            'step_states' => $states,
            'current_step' => $identifier,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function setStepData(CheckoutSession $session, string $identifier, array $data): void
    {
        $paymentData = $session->payment_data ?? [];
        $stepData = $paymentData['checkout_step_data'] ?? [];

        if (! is_array($stepData)) {
            $stepData = [];
        }

        $stepData[$identifier] = $data;
        $paymentData['checkout_step_data'] = $stepData;

        self::persist($session, ['payment_data' => $paymentData]);
    }

    public static function recordCompensation(CheckoutSession $session, string $stepIdentifier, StepResult $result): void
    {
        $paymentData = $session->payment_data ?? [];
        $log = $session->getCompensationLog();

        $log[] = [
            'step_identifier' => $stepIdentifier,
            'status' => $result->status->value,
            'message' => $result->message,
            'data' => $result->data,
            'errors' => $result->errors,
            'recorded_at' => CarbonImmutable::now()->toIso8601String(),
        ];

        $paymentData['checkout_compensation_log'] = $log;

        self::persist($session, ['payment_data' => $paymentData]);
    }

    /**
     * Persist a checkout status transition reliably for cross-request flows.
     *
     * This is the package's single transition path. Spatie's `transitionTo()`
     * already persists via `DefaultTransition::handle()` (one `save()`), and
     * the `updating` hook stamps the terminal lifecycle timestamp in that
     * same write, so no follow-up query is needed.
     *
     * @param  class-string<CheckoutState>  $stateClass
     */
    public static function transitionStatus(CheckoutSession $session, string $stateClass): CheckoutSession
    {
        $session->status->transitionTo($stateClass);

        if ($session->isDirty()) {
            throw new RuntimeException('Checkout session transition persistence was cancelled.');
        }

        return $session;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  class-string<CheckoutState>  $stateClass
     */
    public static function persistAndTransition(CheckoutSession $session, array $attributes, string $stateClass): void
    {
        if ($session->status->is($stateClass)) {
            self::persist($session, $attributes);

            return;
        }

        $session->forceFill($attributes);
        self::transitionStatus($session, $stateClass);
    }

    /** @param array<string, mixed> $attributes */
    public static function persistTotals(CheckoutSession $session, array $attributes): void
    {
        $session->forceFill($attributes);
        $session->grand_total = max(
            0,
            $session->subtotal
                - $session->discount_total
                + $session->shipping_total
                + $session->tax_total,
        );
        if (! $session->save()) {
            throw new RuntimeException('Checkout session totals persistence was cancelled.');
        }
    }

    public static function incrementAttempt(CheckoutSession $session, string $gateway, int $retryLimit): int
    {
        return $session->newQuery()
            ->whereKey($session->getKey())
            ->where('payment_attempts', '<', $retryLimit)
            ->update([
                'payment_attempts' => DB::raw('payment_attempts + 1'),
                'selected_payment_gateway' => $gateway,
            ]);
    }
}
