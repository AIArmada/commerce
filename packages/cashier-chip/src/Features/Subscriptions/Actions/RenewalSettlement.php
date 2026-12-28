<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Actions;

use AIArmada\CashierChip\Data\BillingCycle;
use AIArmada\CashierChip\Enums\SubscriptionStatus;
use AIArmada\CashierChip\Events\SubscriptionRenewed;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\CommerceSupport\Data\RecordReference;
use Carbon\CarbonImmutable;

final class RenewalSettlement
{
    public function settle(Subscription $subscription, ?string $purchaseId = null, bool $advanceBilling = true): void
    {
        $cycle = new BillingCycle(
            $subscription->billing_interval ?? 'month',
            max(1, (int) ($subscription->billing_interval_count ?? 1)),
        );

        if ($advanceBilling) {
            $nextBillingAt = $cycle->advance(
                $subscription->next_billing_at instanceof CarbonImmutable
                    ? $subscription->next_billing_at
                    : CarbonImmutable::now(),
            );
        } else {
            $nextBillingAt = $subscription->next_billing_at instanceof CarbonImmutable
                ? $subscription->next_billing_at
                : null;
        }

        $preserveStatus = in_array($subscription->chip_status, [SubscriptionStatus::Paused, SubscriptionStatus::Canceled], true)
            || $subscription->ended();
        $status = $preserveStatus
            ? $subscription->chip_status
            : ($subscription->onTrial() ? SubscriptionStatus::Trialing : SubscriptionStatus::Active);

        $subscription->forceFill([
            'chip_status' => $status,
            'next_billing_at' => $nextBillingAt,
            'renewed_at' => CarbonImmutable::now(),
            'past_due_at' => null,
        ])->save();

        $reference = new RecordReference($subscription->getMorphClass(), (string) $subscription->getKey());

        $subscription->getConnection()->afterCommit(static function () use ($reference, $purchaseId): void {
            SubscriptionRenewed::dispatch($reference, $purchaseId);
        });
    }
}
