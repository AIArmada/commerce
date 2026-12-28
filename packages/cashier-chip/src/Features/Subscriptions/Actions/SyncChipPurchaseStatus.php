<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Actions;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Billing\Coupon;
use AIArmada\CashierChip\Billing\VoucherIntegration;
use AIArmada\CashierChip\Data\BillingCycle;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Events\PaymentFailed;
use AIArmada\CashierChip\Events\PaymentSucceeded;
use AIArmada\CashierChip\Events\SettledPeriodPurchaseConflict;
use AIArmada\CashierChip\Features\Subscriptions\Models\ProcessedPurchase;
use AIArmada\CashierChip\Features\Subscriptions\Models\RenewalAttempt;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CashierChip\Support\PaymentMethodMetadata;
use AIArmada\Chip\Data\PurchaseData;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;
use Throwable;

final class SyncChipPurchaseStatus
{
    use AsAction;

    /**
     * @param  Model&BillableModel  $billable
     * @param  array<string, mixed>  $purchase
     */
    public function handle(Model $billable, PurchaseData $purchaseData, array $purchase): void
    {
        try {
            DB::transaction(function () use ($billable, $purchaseData, $purchase): void {
                $this->lockPurchase($purchaseData->id);

                if ($this->alreadyProcessed($purchaseData->id, 'payment_succeeded')) {
                    return;
                }

                if ($recurringToken = $purchaseData->recurring_token) {
                    $this->saveRecurringToken($billable, $recurringToken, $purchase);
                }

                if ($subscriptionType = $this->getSubscriptionType($purchase)) {
                    $this->syncSubscriptionPayment($billable, $subscriptionType, $purchaseData, $purchase);
                }

                $couponRecordingFailure = null;

                try {
                    $this->recordCouponUsage($billable, $purchaseData);
                } catch (Throwable $exception) {
                    $couponRecordingFailure = $exception;
                }

                $this->recordProcessedPurchaseMarker($billable, $purchaseData, 'payment_succeeded');

                if ($couponRecordingFailure instanceof Throwable) {
                    DB::afterCommit(static function () use ($billable, $purchaseData, $couponRecordingFailure): void {
                        $metadata = $purchaseData->getMetadata() ?? [];
                        $couponId = is_string($metadata['coupon_id'] ?? null)
                            ? $metadata['coupon_id']
                            : null;

                        Log::warning('CHIP coupon usage recording failed; host reconciliation required.', [
                            'purchase_id' => $purchaseData->id,
                            'coupon_id' => $couponId,
                            'billable_type' => $billable->getMorphClass(),
                            'billable_id' => (string) $billable->getKey(),
                            'exception' => $couponRecordingFailure::class,
                            'message' => $couponRecordingFailure->getMessage(),
                        ]);
                    });
                }

                DB::afterCommit(static function () use ($billable, $purchaseData): void {
                    PaymentSucceeded::dispatch($billable, Arr::except($purchaseData->toArray(), ['recurring_token']));
                });
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    /**
     * @param  Model&BillableModel  $billable
     * @param  array<string, mixed>  $purchase
     */
    public function syncFailed(Model $billable, PurchaseData $purchaseData, array $purchase): void
    {
        try {
            DB::transaction(function () use ($billable, $purchaseData, $purchase): void {
                $this->lockPurchase($purchaseData->id);

                if ($this->alreadyProcessed($purchaseData->id, 'payment_failed')) {
                    return;
                }

                if ($subscriptionType = $this->getSubscriptionType($purchase)) {
                    $subscription = $this->findSubscriptionForWebhook($billable, $subscriptionType, $purchaseData);

                    if ($subscription instanceof Subscription) {
                        $locked = Subscription::query()->forOwner(includeGlobal: false)->whereKey($subscription->getKey())->lockForUpdate()->first();

                        if ($this->alreadyProcessed($purchaseData->id, 'payment_succeeded')) {
                            return;
                        }

                        if ($locked instanceof Subscription
                            && ! $locked->canceled()
                            && ! in_array($locked->chip_status, [SubscriptionStatus::Canceled, SubscriptionStatus::Paused, SubscriptionStatus::IncompleteExpired, SubscriptionStatus::Unpaid, SubscriptionStatus::Incomplete], true)) {
                            $locked->forceFill(['chip_status' => SubscriptionStatus::PastDue])->save();
                        }
                    }
                }

                $this->recordProcessedPurchaseMarker($billable, $purchaseData, 'payment_failed');

                DB::afterCommit(static function () use ($billable, $purchaseData): void {
                    PaymentFailed::dispatch($billable, Arr::except($purchaseData->toArray(), ['recurring_token']));
                });
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            return;
        }
    }

    /**
     * @param  Model&BillableModel  $billable
     * @param  array<string, mixed>  $purchase
     */
    private function saveRecurringToken(Model $billable, string $recurringToken, array $purchase): void
    {
        $transactionData = $purchase['transaction_data'] ?? [];
        $extra = is_array($transactionData) && is_array($transactionData['extra'] ?? null)
            ? $transactionData['extra']
            : [];
        $paymentMethod = is_array($transactionData) && is_string($transactionData['payment_method'] ?? null)
            ? $transactionData['payment_method']
            : null;

        Cashier::paymentMethodStore()->saveForBillable(
            new RecordReference($billable->getMorphClass(), (string) $billable->getKey()),
            $recurringToken,
            attributes: [
                'type' => $paymentMethod,
                'brand' => $paymentMethod,
                'last_four' => $this->lastFourFromMaskedPan($extra['masked_pan'] ?? null),
                'metadata' => PaymentMethodMetadata::fromPurchase($purchase, $paymentMethod),
            ],
            makeDefault: ! $billable->hasDefaultPaymentMethod(),
        );
    }

    /**
     * CHIP exposes card digits as the trailing digits of transaction_data.extra.masked_pan.
     */
    private function lastFourFromMaskedPan(mixed $maskedPan): ?string
    {
        if (! is_string($maskedPan) || preg_match('/(\d{4})$/', $maskedPan, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @param  Model&BillableModel  $billable
     * @param  array<string, mixed>  $purchase
     */
    private function syncSubscriptionPayment(Model $billable, string $subscriptionType, PurchaseData $purchaseData, array $purchase): void
    {
        $subscription = $this->findSubscriptionForWebhook($billable, $subscriptionType, $purchaseData);

        if (! $subscription instanceof Subscription && ! $this->hasExplicitSubscriptionId($purchaseData)) {
            $subscription = $this->provisionFromPurchaseMetadata($billable, $subscriptionType, $purchaseData);
        }

        if (! $subscription instanceof Subscription) {
            return;
        }

        if ($subscription->chip_status === SubscriptionStatus::Canceled || $subscription->canceled()) {
            return;
        }

        $purchaseId = $purchaseData->id;
        $actualAmount = $purchaseData->getAmountInCents();
        $actualCurrency = mb_strtoupper($purchaseData->getCurrency());

        $settledPeriodKey = $subscription->chip_status !== SubscriptionStatus::Incomplete
            && $subscription->next_billing_at instanceof CarbonImmutable
                ? ClaimRenewalAttempt::periodKeyFor($subscription)
                : null;

        try {
            /** @var array{mismatch: false}|array{mismatch: true, expected_amount: int, actual_amount: int, expected_currency: string, actual_currency: string, period_key: string|null}|null $outcome */
            $outcome = DB::transaction(function () use ($billable, $subscription, $purchaseId, $actualAmount, $actualCurrency): ?array {
                $locked = Subscription::query()->forOwner(includeGlobal: false)->lockForUpdate()->find($subscription->id);

                if (! $locked instanceof Subscription) {
                    return null;
                }

                if ($locked->chip_status === SubscriptionStatus::Canceled || $locked->canceled()) {
                    return null;
                }

                if ($this->alreadyProcessed($purchaseId, 'payment_succeeded')) {
                    return null;
                }

                $locked->loadMissing('items');

                $isCheckoutSettlement = $locked->chip_status === SubscriptionStatus::Incomplete;
                $lockedPeriodKey = $isCheckoutSettlement || ! ($locked->next_billing_at instanceof CarbonImmutable)
                    ? null
                    : ClaimRenewalAttempt::periodKeyFor($locked);
                $expectedAttempt = $lockedPeriodKey === null
                    ? null
                    : RenewalAttempt::query()
                        ->where('subscription_id', $locked->id)
                        ->where('period_key', $lockedPeriodKey)
                        ->whereIn('status', ['claimed', 'unknown'])
                        ->where(function ($query) use ($purchaseId): void {
                            $query->whereNull('purchase_id')->orWhere('purchase_id', $purchaseId);
                        })
                        ->orderByDesc('created_at')
                        ->first();
                $expectedAmount = $expectedAttempt->amount_minor ?? $locked->renewalAmount();
                $expectedCurrency = mb_strtoupper($billable->preferredCurrency());

                if ($actualAmount !== $expectedAmount || $actualCurrency !== $expectedCurrency) {
                    $this->recordMismatchAttempt($locked, $purchaseId, $lockedPeriodKey, $actualAmount, $actualCurrency, $expectedCurrency);

                    return [
                        'mismatch' => true,
                        'expected_amount' => $expectedAmount,
                        'actual_amount' => $actualAmount,
                        'expected_currency' => $expectedCurrency,
                        'actual_currency' => $actualCurrency,
                        'period_key' => $lockedPeriodKey,
                    ];
                }

                $advanceBilling = ! ($isCheckoutSettlement
                    && $locked->trial_ends_at instanceof CarbonImmutable
                    && $locked->trial_ends_at->isFuture());

                app(RenewalSettlement::class)->settle($locked, $purchaseId, $advanceBilling);

                $this->completeMatchingAttempt($expectedAttempt, $purchaseId, $actualAmount);
                $this->recordProcessedPurchase($locked, $purchaseId, $lockedPeriodKey, $actualAmount);

                return ['mismatch' => false];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            DB::afterCommit(function () use ($subscription, $purchaseId, $settledPeriodKey): void {
                Log::warning('CHIP settled-period purchase rolled back; host reconciliation required.', [
                    'subscription_id' => $subscription->id,
                    'purchase_id' => $purchaseId,
                    'period_key' => $settledPeriodKey,
                ]);

                SettledPeriodPurchaseConflict::dispatch(new RecordReference($subscription->getMorphClass(), (string) $subscription->getKey()), $purchaseId, $settledPeriodKey);
            });

            return;
        }

        if (($outcome['mismatch'] ?? false) !== true) {
            return;
        }

        $settledPeriodKey = $outcome['period_key'] ?? $settledPeriodKey;

        DB::afterCommit(function () use ($subscription, $purchaseId, $settledPeriodKey, $outcome): void {
            Log::warning('CHIP purchase mismatch; host reconciliation required.', [
                'subscription_id' => $subscription->id,
                'purchase_id' => $purchaseId,
                'period_key' => $settledPeriodKey,
                'expected_amount_minor' => $outcome['expected_amount'],
                'actual_amount_minor' => $outcome['actual_amount'],
                'expected_currency' => $outcome['expected_currency'],
                'actual_currency' => $outcome['actual_currency'],
            ]);

            SettledPeriodPurchaseConflict::dispatch(
                new RecordReference($subscription->getMorphClass(), (string) $subscription->getKey()),
                $purchaseId,
                $settledPeriodKey,
                $outcome['expected_amount'],
                $outcome['actual_amount'],
                $outcome['expected_currency'],
                $outcome['actual_currency'],
            );
        });
    }

    private function findSubscriptionForWebhook(Model $billable, string $subscriptionType, PurchaseData $purchaseData): ?Subscription
    {
        if (OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled && OwnerContext::resolve() === null) {
            return null;
        }

        $metadata = $purchaseData->getMetadata() ?? [];
        $subscriptionId = $metadata['subscription_id'] ?? null;

        if ($subscriptionId !== null && $subscriptionId !== '') {
            if (! is_string($subscriptionId) || ! Str::isUuid($subscriptionId)) {
                return null;
            }

            $subscription = Subscription::query()->forOwner(includeGlobal: false)->whereKey($subscriptionId)->first();

            if ($subscription instanceof Subscription
                && $subscription->billable_type === $billable->getMorphClass()
                && (string) $subscription->billable_id === (string) $billable->getKey()
                && $subscription->type === $subscriptionType) {
                return $subscription;
            }

            return null;
        }

        return Subscription::query()->forOwner(includeGlobal: false)
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', (string) $billable->getKey())
            ->where('type', $subscriptionType)
            ->latest('created_at')
            ->first();
    }

    private function hasExplicitSubscriptionId(PurchaseData $purchaseData): bool
    {
        $metadata = $purchaseData->getMetadata() ?? [];
        $subscriptionId = $metadata['subscription_id'] ?? null;

        return $subscriptionId !== null && $subscriptionId !== '';
    }

    private function provisionFromPurchaseMetadata(Model $billable, string $subscriptionType, PurchaseData $purchaseData): ?Subscription
    {
        $metadata = $purchaseData->getMetadata() ?? [];
        $rawItems = $metadata['items'] ?? null;

        if (is_string($rawItems)) {
            try {
                $rawItems = json_decode($rawItems, true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return null;
            }
        }

        if (! is_array($rawItems) || $rawItems === []) {
            return null;
        }

        $items = [];

        foreach ($rawItems as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $price = $item['price'] ?? (is_string($key) ? $key : null);

            if (! is_string($price) || mb_trim($price) === '') {
                continue;
            }

            $items[$price] = [...$item, 'price' => $price];
        }

        if ($items === []) {
            return null;
        }

        $interval = is_string($metadata['billing_interval'] ?? null) && $metadata['billing_interval'] !== ''
            ? $metadata['billing_interval']
            : 'month';
        $intervalCount = max(1, (int) ($metadata['billing_interval_count'] ?? 1));

        try {
            $cycle = new BillingCycle($interval, $intervalCount);
        } catch (Throwable) {
            $cycle = new BillingCycle;
        }

        $trialEndsAt = null;
        $trialRaw = $metadata['trial_ends_at'] ?? null;

        if (is_string($trialRaw) && mb_trim($trialRaw) !== '') {
            try {
                $parsed = CarbonImmutable::parse($trialRaw);

                if ($parsed->isFuture()) {
                    $trialEndsAt = $parsed;
                }
            } catch (Throwable) {
            }
        }

        $couponId = is_string($metadata['coupon_id'] ?? null) && $metadata['coupon_id'] !== ''
            ? $metadata['coupon_id']
            : null;
        $couponDiscount = max(0, (int) ($metadata['coupon_discount'] ?? 0));
        $couponDuration = $this->couponDuration($couponId);

        return app(ProvisionCheckoutSubscription::class)->handle(
            billable: $billable,
            type: $subscriptionType,
            items: $items,
            cycle: $cycle,
            trialEndsAt: $trialEndsAt,
            couponId: $couponId,
            couponDiscount: $couponDiscount,
            couponDuration: $couponDuration,
            chipId: $purchaseData->id,
        );
    }

    private function couponDuration(?string $couponId): ?string
    {
        if ($couponId === null || $couponId === '') {
            return null;
        }

        try {
            $voucher = VoucherIntegration::service()->find($couponId);

            return $voucher !== null ? (new Coupon($voucher))->duration() : 'once';
        } catch (Throwable) {
            return 'once';
        }
    }

    /** @param Model&BillableModel $billable */
    private function recordCouponUsage(Model $billable, PurchaseData $purchaseData): void
    {
        $metadata = $purchaseData->getMetadata() ?? [];
        $couponId = $metadata['coupon_id'] ?? null;
        $discount = $metadata['coupon_discount'] ?? null;

        if (! is_string($couponId) || $couponId === '' || ! is_numeric($discount) || (int) $discount <= 0) {
            return;
        }

        $currency = mb_strtoupper($purchaseData->getCurrency());

        if ($currency === '') {
            $currency = mb_strtoupper($billable->preferredCurrency());
        }

        VoucherIntegration::service()->recordUsage(
            code: $couponId,
            discountAmount: new Money((int) $discount, new Currency($currency), false),
            channel: 'checkout',
            metadata: ['purchase_id' => $purchaseData->id],
            redeemedBy: $billable,
        );
    }

    private function recordProcessedPurchaseMarker(Model $billable, PurchaseData $purchaseData, string $event): void
    {
        $billableId = $billable->getKey();

        if (! is_string($billableId) && ! is_int($billableId)) {
            return;
        }

        $record = new ProcessedPurchase;
        $record->forceFill([
            'billable_type' => $billable->getMorphClass(),
            'billable_id' => $billableId,
            'purchase_id' => $purchaseData->id,
            'event' => $event,
            'amount_minor' => $purchaseData->getAmountInCents(),
            'processed_at' => CarbonImmutable::now(),
        ]);

        if (OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
            $owner = OwnerContext::resolve();

            if ($owner !== null) {
                $record->assignOwner($owner);
            }
        }

        $record->save();
    }

    private function lockPurchase(string $purchaseId): void
    {
        DB::select(
            'select pg_advisory_xact_lock(hashtextextended(?, 0))',
            ['cashier-chip:purchase:' . $purchaseId],
            false,
        );
    }

    private function alreadyProcessed(string $purchaseId, string $event): bool
    {
        $events = $event === 'payment_failed'
            ? ['payment_failed', 'payment_succeeded']
            : ['payment_succeeded'];

        if (ProcessedPurchase::query()
            ->withoutOwnerScope()
            ->where('purchase_id', $purchaseId)
            ->whereIn('event', $events)
            ->exists()) {
            return true;
        }

        if (OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled && OwnerContext::resolve() === null) {
            return false;
        }

        return RenewalAttempt::query()
            ->where('purchase_id', $purchaseId)
            ->whereIn('status', ['completed', 'mismatch'])
            ->exists();
    }

    private function completeMatchingAttempt(?RenewalAttempt $attempt, string $purchaseId, int $actualAmount): void
    {
        if (! $attempt instanceof RenewalAttempt) {
            return;
        }

        RenewalAttempt::query()
            ->whereKey($attempt->id)
            ->whereIn('status', ['claimed', 'unknown'])
            ->update([
                'status' => 'completed',
                'purchase_id' => $purchaseId,
                'amount_minor' => $actualAmount,
                'last_error_code' => null,
                'lease_expires_at' => null,
                'completed_at' => CarbonImmutable::now(),
                'updated_at' => CarbonImmutable::now(),
            ]);
    }

    private function recordProcessedPurchase(Subscription $subscription, string $purchaseId, ?string $periodKey, int $actualAmount): void
    {
        $existing = RenewalAttempt::query()
            ->where('purchase_id', $purchaseId)
            ->orderByDesc('created_at')
            ->lockForUpdate()
            ->first();

        if ($existing instanceof RenewalAttempt) {
            if (in_array($existing->status, ['completed', 'mismatch'], true)) {
                return;
            }

            if (in_array($existing->status, ['claimed', 'unknown'], true)) {
                $this->completeMatchingAttempt($existing, $purchaseId, $actualAmount);

                return;
            }
        }

        $effectivePeriodKey = $periodKey;

        if ($periodKey !== null) {
            $holder = RenewalAttempt::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_key', $periodKey)
                ->lockForUpdate()
                ->first();

            if ($holder instanceof RenewalAttempt
                && (in_array($holder->status, ['failed', 'skipped'], true) || $existing instanceof RenewalAttempt)) {
                $effectivePeriodKey = null;
            }
        }

        RenewalAttempt::create([
            'subscription_id' => $subscription->id,
            'status' => 'completed',
            'amount_minor' => $actualAmount,
            'period_key' => $effectivePeriodKey,
            'purchase_id' => $purchaseId,
            'completed_at' => CarbonImmutable::now(),
        ]);
    }

    private function recordMismatchAttempt(
        Subscription $subscription,
        string $purchaseId,
        ?string $periodKey,
        int $actualAmount,
        string $actualCurrency,
        string $expectedCurrency,
    ): void {
        $code = $actualCurrency !== $expectedCurrency ? 'CURRENCY_MISMATCH' : 'AMOUNT_MISMATCH';

        $matched = RenewalAttempt::query()
            ->where('subscription_id', $subscription->id)
            ->whereIn('status', ['claimed', 'unknown'])
            ->where('purchase_id', $purchaseId)
            ->orderByDesc('created_at')
            ->first();

        if ($matched instanceof RenewalAttempt) {
            RenewalAttempt::query()
                ->whereKey($matched->id)
                ->whereIn('status', ['claimed', 'unknown'])
                ->update([
                    'status' => 'mismatch',
                    'amount_minor' => $actualAmount,
                    'last_error_code' => $code,
                    'lease_expires_at' => null,
                    'completed_at' => CarbonImmutable::now(),
                    'updated_at' => CarbonImmutable::now(),
                ]);

            return;
        }

        if (RenewalAttempt::query()->where('purchase_id', $purchaseId)->whereIn('status', ['completed', 'mismatch'])->exists()) {
            return;
        }

        $effectivePeriodKey = $periodKey;

        if ($periodKey !== null) {
            $occupied = RenewalAttempt::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_key', $periodKey)
                ->exists();

            if ($occupied) {
                $effectivePeriodKey = null;
            }
        }

        RenewalAttempt::create([
            'subscription_id' => $subscription->id,
            'status' => 'mismatch',
            'amount_minor' => $actualAmount,
            'period_key' => $effectivePeriodKey,
            'purchase_id' => $purchaseId,
            'last_error_code' => $code,
            'completed_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function getSubscriptionType(array $payload): ?string
    {
        $metadata = Arr::get($payload, 'purchase.metadata', []);

        if (! is_array($metadata)) {
            return null;
        }

        $subscriptionType = $metadata['subscription_type'] ?? null;

        if (is_string($subscriptionType) && $subscriptionType !== '') {
            return $subscriptionType;
        }

        if (OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled && OwnerContext::resolve() === null) {
            return null;
        }

        $subscriptionId = $metadata['subscription_id'] ?? null;

        if (! is_string($subscriptionId) || ! Str::isUuid($subscriptionId)) {
            return null;
        }

        $resolvedType = Subscription::query()
            ->forOwner(includeGlobal: false)
            ->whereKey($subscriptionId)
            ->value('type');

        return is_string($resolvedType) && $resolvedType !== '' ? $resolvedType : null;
    }
}
