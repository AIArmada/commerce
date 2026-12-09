<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Actions;

use AIArmada\Cashier\Contracts\SubscriptionContract;
use AIArmada\Cashier\Events\SubscriptionCanceled;
use AIArmada\Cashier\Support\ActionGuard;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class CancelSubscription
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $options
     */
    public function handle(SubscriptionContract $subscription, bool $immediate = false, array $options = []): SubscriptionContract
    {
        ActionGuard::assertSubscriptionInScope($subscription);

        if ($immediate) {
            $subscription->cancelNow();
        } else {
            $subscription->cancel();
        }

        SubscriptionCanceled::dispatch($subscription);

        return $subscription;
    }
}
