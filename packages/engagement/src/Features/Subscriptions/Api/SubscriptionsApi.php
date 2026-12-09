<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Subscriptions\Api;

use AIArmada\Engagement\Data\SubscriptionData;

interface SubscriptionsApi
{
    public function subscriptionModelClass(): string;

    /**
     * @param  array<array-key, mixed>  $criteria
     * @param  array<string, mixed>  $options
     */
    public function subscribeByIdentity(string $subscriberType, string $subscriberId, ?string $subjectType = null, ?string $subjectId = null, string $subscriptionType = 'updates', array $criteria = [], array $options = []): SubscriptionData;

    public function muteSubscriptionById(string $subscriptionId): SubscriptionData;

    public function unmuteSubscriptionById(string $subscriptionId): SubscriptionData;

    public function unsubscribeById(string $subscriptionId): void;

    public function activeSubscriptionCount(): int;
}
