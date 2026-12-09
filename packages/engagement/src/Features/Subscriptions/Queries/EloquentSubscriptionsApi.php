<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Subscriptions\Queries;

use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Contracts\Subscribable;
use AIArmada\Engagement\Data\SubscriptionData;
use AIArmada\Engagement\Enums\SubscriptionStatus;
use AIArmada\Engagement\Features\Subscriptions\Actions\ManageSubscriptionsAction;
use AIArmada\Engagement\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;
use AIArmada\Engagement\Support\EngagementIdentityResolver;
use InvalidArgumentException;

final readonly class EloquentSubscriptionsApi implements SubscriptionsApi
{
    public function __construct(
        private ManageSubscriptionsAction $subscriptions,
        private SubscriptionDataMapper $mapper,
    ) {}

    public function subscriptionModelClass(): string
    {
        return Subscription::class;
    }

    public function subscribeByIdentity(string $subscriberType, string $subscriberId, ?string $subjectType = null, ?string $subjectId = null, string $subscriptionType = 'updates', array $criteria = [], array $options = []): SubscriptionData
    {
        if (($subjectType === null) !== ($subjectId === null)) {
            throw new InvalidArgumentException('Engagement subject identity type and id must be provided together.');
        }

        $subject = $subjectType !== null && $subjectId !== null
            ? EngagementIdentityResolver::subject($subjectType, $subjectId, Subscribable::class)
            : null;

        return $this->mapper->fromSubscription($this->subscriptions->subscribe(
            EngagementIdentityResolver::actor($subscriberType, $subscriberId),
            $subject,
            $subscriptionType,
            $criteria,
            $options,
        ));
    }

    public function muteSubscriptionById(string $subscriptionId): SubscriptionData
    {
        return $this->mapper->fromSubscription($this->subscriptions->muteSubscription($this->subscription($subscriptionId)));
    }

    public function unmuteSubscriptionById(string $subscriptionId): SubscriptionData
    {
        return $this->mapper->fromSubscription($this->subscriptions->unmuteSubscription($this->subscription($subscriptionId)));
    }

    public function unsubscribeById(string $subscriptionId): void
    {
        $subscription = $this->subscription($subscriptionId);
        $subjectValue = $subscription->getRelationValue('subscribable');
        $subject = $subjectValue === null
            ? null
            : EngagementIdentityResolver::requireRelation($subjectValue, Subscribable::class);

        $criteria = $subscription->criteria ?? [];

        $this->subscriptions->unsubscribe(
            EngagementIdentityResolver::requireRelation($subscription->getRelationValue('subscriber'), CanInteract::class),
            $subject,
            (string) $subscription->subscription_type,
            is_array($criteria) ? $criteria : [],
        );
    }

    public function activeSubscriptionCount(): int
    {
        return Subscription::query()->forOwner()->where('status', SubscriptionStatus::Active)->count();
    }

    private function subscription(string $subscriptionId): Subscription
    {
        return Subscription::query()->findOrFail($subscriptionId);
    }
}
