<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Subscriptions\Queries;

use AIArmada\Engagement\Data\SubscriptionData;
use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;
use BackedEnum;

final readonly class SubscriptionDataMapper
{
    public function fromSubscription(Subscription $subscription): SubscriptionData
    {
        $status = $subscription->status;

        return new SubscriptionData(
            id: (string) $subscription->id,
            subscriber_type: (string) $subscription->subscriber_type,
            subscriber_id: (string) $subscription->subscriber_id,
            subscribable_type: $subscription->subscribable_type !== null ? (string) $subscription->subscribable_type : null,
            subscribable_id: $subscription->subscribable_id !== null ? (string) $subscription->subscribable_id : null,
            subscription_type: (string) $subscription->subscription_type,
            status: $status instanceof BackedEnum ? (string) $status->value : (string) $status,
            notification_level: $subscription->notification_level,
        );
    }
}
