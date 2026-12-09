<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Actions;

use AIArmada\CashierChip\Billing\Cashier;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Features\Subscriptions\Models\RenewalAttempt;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class ClaimRenewalAttempt
{
    use AsAction;

    public function handle(string $subscriptionId): ?RenewalAttempt
    {
        try {
            return DB::transaction(function () use ($subscriptionId): ?RenewalAttempt {
                if (OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->enabled) {
                    OwnerWriteGuard::findOrFailForOwner(
                        Subscription::class,
                        $subscriptionId,
                        includeGlobal: OwnerScopeConfigFactory::fromConfig('cashier-chip.owner')->includeGlobal,
                        message: 'Subscription is not accessible in the current owner scope.',
                    );
                }

                $subscription = Subscription::query()
                    ->with('items')
                    ->lockForUpdate()
                    ->find($subscriptionId);

                if (($subscription instanceof Subscription) === false) {
                    return null;
                }

                if (self::canRenew($subscription) === false) {
                    return null;
                }

                $periodKey = self::periodKeyFor($subscription);

                $existingClaim = RenewalAttempt::query()
                    ->where('subscription_id', $subscription->id)
                    ->where('period_key', $periodKey)
                    ->where('status', 'claimed')
                    ->where('lease_expires_at', '>', CarbonImmutable::now())
                    ->exists();

                if ($existingClaim) {
                    return null;
                }

                $amountMinor = $subscription->renewalAmount();

                if ($amountMinor > Cashier::maximumAmount()) {
                    return null;
                }

                $leaseMinutes = max(1, (int) config('cashier-chip.renewals.lease_minutes', 30));

                return RenewalAttempt::create([
                    'subscription_id' => $subscription->id,
                    'status' => 'claimed',
                    'amount_minor' => $amountMinor,
                    'period_key' => $periodKey,
                    'lease_expires_at' => CarbonImmutable::now()->addMinutes($leaseMinutes),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    public static function periodKeyFor(Subscription $subscription): string
    {
        $nextBilling = $subscription->next_billing_at ?? throw new LogicException('Renewal requires a next billing date.');

        return ($subscription->billing_interval ?? 'month') === 'month'
            ? $nextBilling->format('Y-m')
            : $nextBilling->toIso8601String();
    }

    public static function canRenew(Subscription $subscription): bool
    {
        return in_array($subscription->chip_status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)
            && $subscription->next_billing_at !== null
            && $subscription->next_billing_at->isFuture() === false
            && ($subscription->ends_at === null || ($subscription->ends_at->isFuture() && $subscription->next_billing_at->lt($subscription->ends_at)));
    }
}
