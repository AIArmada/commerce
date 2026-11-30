<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Actions;

use AIArmada\CashierChip\Actions\ChargeChipCustomer;
use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Data\BillingCycle;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Events\SubscriptionRenewalFailed;
use AIArmada\CashierChip\Events\SubscriptionRenewed;
use AIArmada\CashierChip\Features\Subscriptions\Models\RenewalAttempt;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Payment\Payment;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\Chip\Exceptions\ChipValidationException;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerBatchRunner;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final readonly class RenewSubscriptions
{
    public function __construct(private ClaimRenewalAttempt $claimRenewalAttempt) {}

    /** @return array{renewed:int,failed:int,unknown:int,skipped:int} */
    public function handle(bool $dryRun, int $graceHours, ?Closure $onDryRun = null): array
    {
        return $this->batchRunner()->run(fn (): array => $this->processRenewals($dryRun, $graceHours, $onDryRun))
            ?? ['renewed' => 0, 'failed' => 0, 'unknown' => 0, 'skipped' => 0];
    }

    private function batchRunner(): OwnerBatchRunner
    {
        return new OwnerBatchRunner(Subscription::class, [
            'enabled' => 'cashier-chip.features.owner.enabled',
            'include_global' => 'cashier-chip.features.owner.include_global',
        ]);
    }

    /** @return array{renewed:int,failed:int,unknown:int,skipped:int} */
    public function processRenewals(bool $dryRun, int $graceHours, ?Closure $onDryRun = null): array
    {
        $summary = ['renewed' => 0, 'failed' => 0, 'unknown' => 0, 'skipped' => 0];
        Subscription::query()
            ->whereActive()
            ->whereNotNull('next_billing_at')
            ->where('next_billing_at', '<=', CarbonImmutable::now()->subHours($graceHours))
            ->select('id')
            ->orderBy('id')
            ->chunkById(max(1, (int) config('cashier-chip.renewals.chunk_size', 100)), function ($subscriptions) use ($dryRun, $onDryRun, &$summary): void {
                foreach ($subscriptions as $subscription) {
                    if ($dryRun) {
                        $summary['renewed']++;
                        $onDryRun?->__invoke((string) $subscription->id);

                        continue;
                    }

                    $reconciled = $this->reconcileUnknownAttempt((string) $subscription->id);

                    if ($reconciled !== null) {
                        $summary[$reconciled]++;

                        // Failed and skipped reconciliations terminally resolve
                        // the current period (a failed row occupies the period
                        // unique, or the subject is invalid / held elsewhere),
                        // so no fresh claim can succeed. Renewed falls through
                        // so a still-overdue subscription can catch up.
                        if ($reconciled !== 'renewed') {
                            continue;
                        }
                    }

                    $attempt = $this->claimRenewalAttempt->handle((string) $subscription->id);

                    if (! $attempt instanceof RenewalAttempt) {
                        $summary['skipped']++;

                        continue;
                    }

                    $outcome = $this->executeAttempt($attempt);
                    $summary[$outcome]++;
                }
            }, 'id');

        return $summary;
    }

    /** @return 'renewed'|'failed'|'unknown'|'skipped' */
    public function executeAttempt(RenewalAttempt $attempt): string
    {
        if ((bool) config('cashier-chip.features.owner.enabled', false)) {
            /** @var RenewalAttempt $guardedAttempt */
            $guardedAttempt = OwnerWriteGuard::findOrFailForOwner(
                RenewalAttempt::class,
                (string) $attempt->getKey(),
                includeGlobal: (bool) config('cashier-chip.features.owner.include_global', false),
                message: 'Renewal attempt is not accessible in the current owner scope.',
            );
            $attempt = $guardedAttempt;
        }

        $subscription = $attempt->subscription()->with(['billable', 'items'])->first();
        $billable = $subscription?->billable;

        if (! $subscription instanceof Subscription || ! $billable instanceof Model || ! $billable instanceof BillableModel) {
            $this->recordSkipped($attempt, 'INVALID_RENEWAL_SUBJECT');

            return 'skipped';
        }

        if ($attempt->purchase_id === null && ! ClaimRenewalAttempt::canRenew($subscription)) {
            $this->recordUnknown($attempt, null, 'RENEWAL_NOT_ELIGIBLE');

            return 'unknown';
        }

        // Unknown item prices count as zero in renewalAmount(). A zero (or
        // reduced) frozen amount is only billable when every price is known;
        // otherwise the subscription cannot be priced and must go past due
        // instead of renewing for free or undercharging.
        if ($subscription->hasUnknownPrices()) {
            $this->recordFailure($attempt, $subscription, 'INVALID_RENEWAL_AMOUNT');

            return 'failed';
        }

        /** @var Model&BillableModel $billable */
        if ($attempt->amount_minor === 0) {
            $this->recordSuccess($attempt, $subscription);

            return 'renewed';
        }

        if (! Cashier::isAmountWithinBounds($attempt->amount_minor)) {
            $this->recordFailure($attempt, $subscription, 'INVALID_RENEWAL_AMOUNT');

            return 'failed';
        }

        $recurringToken = $subscription->recurringToken();

        if ($recurringToken === null || $recurringToken === '') {
            $this->recordFailure($attempt, $subscription, 'MISSING_PAYMENT_METHOD');

            return 'failed';
        }

        $knownPurchaseId = $attempt->purchase_id;

        try {
            $payment = $attempt->purchase_id !== null
                ? new Payment(Cashier::chip()->getPurchase($attempt->purchase_id))
                : ChargeChipCustomer::run(
                    billable: $billable,
                    amount: $attempt->amount_minor,
                    recurringToken: $recurringToken,
                    options: [
                        'product_name' => "Subscription: {$subscription->type}",
                        'reference' => "Renewal {$attempt->id}",
                        'idempotency_key' => "renewal-{$attempt->id}",
                        'metadata' => [
                            'subscription_id' => $subscription->id,
                            'renewal_attempt_id' => $attempt->id,
                            'renewal_period' => $attempt->period_key,
                        ],
                    ],
                    onPurchaseCreated: function (PurchaseData $purchase) use ($attempt, &$knownPurchaseId): void {
                        $knownPurchaseId = $purchase->id;
                        $recorded = RenewalAttempt::query()
                            ->whereKey($attempt->id)
                            ->whereIn('status', ['claimed', 'unknown'])
                            ->where(function ($query) use ($purchase): void {
                                $query->whereNull('purchase_id')->orWhere('purchase_id', $purchase->id);
                            })
                            ->update([
                                'purchase_id' => $purchase->id,
                                'updated_at' => CarbonImmutable::now(),
                            ]);

                        if ($recorded !== 1) {
                            throw new RuntimeException('Renewal attempt is no longer claimable.');
                        }
                    },
                );

            if ($payment->isSucceeded()) {
                $this->recordSuccess($attempt, $subscription, $payment);

                return 'renewed';
            }

            if ($payment->isPending()) {
                $this->recordUnknown($attempt, $payment->id(), 'PAYMENT_PENDING');

                return 'unknown';
            }

            $this->recordFailure($attempt, $subscription, 'PAYMENT_DECLINED');

            return 'failed';
        } catch (ChipValidationException $exception) {
            if ($exception->isIdempotencyReconciliationRequired()) {
                Log::warning('CHIP renewal idempotency reservation requires reconciliation.', [
                    'renewal_attempt_id' => $attempt->id,
                ]);
                $this->recordFailure($attempt, $subscription, 'IDEMPOTENCY_RECONCILIATION_REQUIRED');

                return 'failed';
            }

            Log::warning('CHIP renewal outcome requires reconciliation.', [
                'renewal_attempt_id' => $attempt->id,
                'exception' => $exception::class,
            ]);
            $this->recordUnknown($attempt, $knownPurchaseId, 'TRANSPORT_OUTCOME_UNKNOWN');

            return 'unknown';
        } catch (Throwable $throwable) {
            Log::warning('CHIP renewal outcome requires reconciliation.', [
                'renewal_attempt_id' => $attempt->id,
                'exception' => $throwable::class,
            ]);
            $this->recordUnknown($attempt, $knownPurchaseId, 'TRANSPORT_OUTCOME_UNKNOWN');

            return 'unknown';
        }
    }

    /**
     * Reconcile the latest 'unknown' renewal attempt before claiming a new one.
     *
     * @return string|null The outcome when an unknown attempt was handled, null when none blocks this subscription.
     */
    /** @return 'renewed'|'failed'|'unknown'|'skipped'|null */
    private function reconcileUnknownAttempt(string $subscriptionId): ?string
    {
        $unknown = RenewalAttempt::query()
            ->where('subscription_id', $subscriptionId)
            ->where('status', 'unknown')
            ->orderByDesc('created_at')
            ->first();

        if (! $unknown instanceof RenewalAttempt) {
            return $this->failExpiredClaim($subscriptionId);
        }

        if ($unknown->purchase_id === null) {
            $reclaimed = DB::transaction(function () use ($unknown): ?RenewalAttempt {
                $locked = RenewalAttempt::query()->lockForUpdate()->find($unknown->id);

                if (! $locked instanceof RenewalAttempt || $locked->status !== 'unknown') {
                    return null;
                }

                $leaseMinutes = max(1, (int) config('cashier-chip.renewals.lease_minutes', 30));

                $locked->forceFill([
                    'status' => 'claimed',
                    'last_error_code' => null,
                    'lease_expires_at' => CarbonImmutable::now()->addMinutes($leaseMinutes),
                ])->save();

                return $locked;
            });

            if (! $reclaimed instanceof RenewalAttempt) {
                return 'skipped';
            }

            return $this->executeAttempt($reclaimed);
        }

        try {
            $payment = new Payment(Cashier::chip()->getPurchase($unknown->purchase_id));
        } catch (Throwable) {
            return 'unknown';
        }

        $subscription = $unknown->subscription()->with('items')->first();

        if (! $subscription instanceof Subscription) {
            $this->recordSkipped($unknown, 'INVALID_RENEWAL_SUBJECT');

            return 'skipped';
        }

        if ($payment->isSucceeded()) {
            $this->recordSuccess($unknown, $subscription, $payment);

            return 'renewed';
        }

        if ($payment->isPending()) {
            return 'unknown';
        }

        $this->recordFailure($unknown, $subscription, 'PAYMENT_DECLINED');

        return 'failed';
    }

    /**
     * Fail a lease-expired 'claimed' attempt that no worker completed.
     *
     * The (subscription, period) unique blocks any fresh claim while the
     * expired row exists, so without this the subscription would sit active
     * but overdue forever. The charge outcome is unknowable (no purchase
     * id was recorded), so the attempt fails closed to past-due — the
     * same terminal state as a declined payment — and a fresh customer
     * payment can revive the subscription through the purchase webhook.
     * Recharging blindly here could double-charge; hosts reconcile
     * ambiguous gateway outcomes out of band.
     *
     * @return string|null The outcome when an expired claim was handled, null when none blocks this subscription.
     */
    /** @return 'failed'|'skipped'|null */
    private function failExpiredClaim(string $subscriptionId): ?string
    {
        $expired = RenewalAttempt::query()
            ->where('subscription_id', $subscriptionId)
            ->where('status', 'claimed')
            ->where(function ($query): void {
                $query->whereNull('lease_expires_at')
                    ->orWhere('lease_expires_at', '<=', CarbonImmutable::now());
            })
            ->orderByDesc('created_at')
            ->first();

        if (! $expired instanceof RenewalAttempt) {
            return null;
        }

        $subscription = $expired->subscription()->with('items')->first();

        if (! $subscription instanceof Subscription) {
            $this->recordSkipped($expired, 'INVALID_RENEWAL_SUBJECT');

            return 'skipped';
        }

        Log::warning('CHIP renewal claim expired without an outcome; failing closed to past-due.', [
            'renewal_attempt_id' => $expired->id,
            'subscription_id' => $subscription->id,
        ]);

        $this->recordFailure($expired, $subscription, 'CLAIM_EXPIRED');

        return 'failed';
    }

    private function recordSuccess(RenewalAttempt $attempt, Subscription $subscription, ?Payment $payment = null): void
    {
        $changed = DB::transaction(function () use ($attempt, $subscription, $payment): bool {
            $lockedAttempt = RenewalAttempt::query()->lockForUpdate()->find($attempt->id);
            $lockedSubscription = Subscription::query()->with('items')->lockForUpdate()->find($subscription->id);

            if (! $lockedAttempt instanceof RenewalAttempt || ! $lockedSubscription instanceof Subscription || ! in_array($lockedAttempt->status, ['claimed', 'unknown'], true)) {
                return false;
            }

            $nextBillingAt = $lockedSubscription->next_billing_at instanceof CarbonImmutable
                ? (new BillingCycle(
                    $lockedSubscription->billing_interval ?? 'month',
                    (int) $lockedSubscription->billing_interval_count,
                ))->advance($lockedSubscription->next_billing_at)
                : null;
            $lockedSubscription->forceFill([
                'chip_status' => in_array($lockedSubscription->chip_status, [SubscriptionStatus::Paused, SubscriptionStatus::Canceled], true) || $lockedSubscription->ended()
                    ? $lockedSubscription->chip_status
                    : SubscriptionStatus::Active,
                'next_billing_at' => $nextBillingAt,
                'renewed_at' => CarbonImmutable::now(),
                'past_due_at' => null,
            ])->save();
            $lockedAttempt->forceFill([
                'status' => 'completed',
                'purchase_id' => $payment?->id(),
                'last_error_code' => null,
                'lease_expires_at' => null,
                'completed_at' => CarbonImmutable::now(),
            ])->save();

            return true;
        }, attempts: 3);

        if ($changed) {
            SubscriptionRenewed::dispatch(new RecordReference($subscription->getMorphClass(), (string) $subscription->getKey()), $payment?->id());
        }
    }

    private function recordUnknown(RenewalAttempt $attempt, ?string $purchaseId, string $code): void
    {
        RenewalAttempt::query()->whereKey($attempt->id)->where('status', 'claimed')->update([
            'status' => 'unknown',
            'purchase_id' => $purchaseId ?? $attempt->purchase_id,
            'last_error_code' => $code,
            'lease_expires_at' => null,
            'updated_at' => CarbonImmutable::now(),
        ]);
    }

    private function recordSkipped(RenewalAttempt $attempt, string $code): void
    {
        RenewalAttempt::query()->whereKey($attempt->id)->whereIn('status', ['claimed', 'unknown'])->update([
            'status' => 'skipped',
            'last_error_code' => $code,
            'lease_expires_at' => null,
            'completed_at' => CarbonImmutable::now(),
            'updated_at' => CarbonImmutable::now(),
        ]);
    }

    private function recordFailure(RenewalAttempt $attempt, ?Subscription $subscription, string $code): void
    {
        $changed = DB::transaction(function () use ($attempt, $subscription, $code): bool {
            $lockedAttempt = RenewalAttempt::query()->lockForUpdate()->find($attempt->id);

            if (! $lockedAttempt instanceof RenewalAttempt || ! in_array($lockedAttempt->status, ['claimed', 'unknown'], true)) {
                return false;
            }

            $lockedAttempt->forceFill([
                'status' => 'failed',
                'last_error_code' => $code,
                'lease_expires_at' => null,
                'completed_at' => CarbonImmutable::now(),
            ])->save();

            if ($subscription instanceof Subscription) {
                Subscription::query()->whereKey($subscription->id)
                    ->whereIn('chip_status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue])
                    ->where(function ($query): void {
                        $query->whereNull('ends_at')->orWhere('ends_at', '>', CarbonImmutable::now());
                    })->update([
                        'chip_status' => SubscriptionStatus::PastDue,
                        'past_due_at' => CarbonImmutable::now(),
                        'updated_at' => CarbonImmutable::now(),
                    ]);
            }

            return true;
        }, attempts: 3);

        if ($changed && $subscription instanceof Subscription) {
            SubscriptionRenewalFailed::dispatch(new RecordReference($subscription->getMorphClass(), (string) $subscription->getKey()), $code);
        }
    }
}
