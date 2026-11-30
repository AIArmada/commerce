<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Subscriptions\Api;

interface ReadsSubscriptionState
{
    /** @return array<int, array<string, mixed>> */
    public function subscriptionsFor(mixed $subscriber, mixed $subject = null): array;
}
