<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Actions;

use AIArmada\Cashier\Events\SubscriptionCanceled;
use AIArmada\Cashier\Events\SubscriptionResumed;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Queries\FindCustomerSubscription;
use AIArmada\Cashier\Queries\FindOwnerSubscription;
use AIArmada\Cashier\Support\UnifiedSubscription;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final readonly class ChangeCustomerSubscription
{
    public function __construct(
        private FindCustomerSubscription $subscriptions,
        private FindOwnerSubscription $ownerSubscriptions,
        private SubscriptionPolicy $policy,
    ) {}

    public function cancel(Model $user, string $gateway, string $id): void
    {
        $this->change($user, $this->subscriptions->handle($user, $gateway, $id), 'cancel');
    }

    public function resume(Model $user, string $gateway, string $id): void
    {
        $this->change($user, $this->subscriptions->handle($user, $gateway, $id), 'resume');
    }

    public function cancelForOwner(Model $user, string $gateway, string $id): void
    {
        $this->change($user, $this->ownerSubscriptions->handle($gateway, $id), 'cancel');
    }

    public function resumeForOwner(Model $user, string $gateway, string $id): void
    {
        $this->change($user, $this->ownerSubscriptions->handle($gateway, $id), 'resume');
    }

    /**
     * Validate the full bulk selection before mutating any subscription.
     *
     * @param  list<array{gateway: string, id: string}>  $references
     */
    public function cancelManyForOwner(Model $user, array $references): void
    {
        $deduplicated = [];

        foreach ($references as $reference) {
            $key = $reference['gateway'] . ':' . mb_trim($reference['id']);

            $deduplicated[$key] = [
                'gateway' => $reference['gateway'],
                'id' => mb_trim($reference['id']),
            ];
        }

        $references = array_values($deduplicated);
        $subscriptions = $this->ownerSubscriptions->many($references);
        $resolved = [];

        foreach ($references as $reference) {
            $key = $reference['gateway'] . ':' . $reference['id'];
            $subscription = $subscriptions->get($key);

            if ($subscription === null) {
                throw new AuthorizationException('Subscription is not accessible.');
            }

            $this->assertCanChange($user, $subscription, 'cancel');
            $resolved[] = $subscription;
        }

        foreach ($resolved as $subscription) {
            $this->apply($subscription, 'cancel');
        }
    }

    private function change(Model $user, ?UnifiedSubscription $subscription, string $operation): void
    {
        if ($subscription === null) {
            throw new AuthorizationException('Subscription is not accessible.');
        }

        $this->assertCanChange($user, $subscription, $operation);
        $this->apply($subscription, $operation);
    }

    private function assertCanChange(Model $user, UnifiedSubscription $subscription, string $operation): void
    {
        $allowed = $operation === 'cancel'
            ? $this->policy->cancel($user, $subscription->original)
            : $this->policy->resume($user, $subscription->original);

        if (! $allowed) {
            throw new AuthorizationException('Subscription is not accessible.');
        }

        $available = $operation === 'cancel'
            ? $subscription->status->isCancelable() && method_exists($subscription->original, 'cancel')
            : $subscription->status->isResumable() && method_exists($subscription->original, 'resume');

        if (! $available) {
            throw new RuntimeException(sprintf('Subscription cannot be %s in its current state.', $operation === 'cancel' ? 'canceled' : 'resumed'));
        }
    }

    private function apply(UnifiedSubscription $subscription, string $operation): void
    {
        $contract = $subscription->contract();

        if ($operation === 'cancel') {
            $contract->cancel();
            SubscriptionCanceled::dispatch($contract);

            return;
        }

        $contract->resume();
        SubscriptionResumed::dispatch($contract);
    }
}
