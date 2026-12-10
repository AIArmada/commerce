<?php

declare(strict_types=1);

namespace AIArmada\Engagement\Features\Subscriptions;

use AIArmada\Engagement\Features\Subscriptions\Actions\ManageSubscriptionsAction;
use AIArmada\Engagement\Features\Subscriptions\Api\ReadsSubscriptionState;
use AIArmada\Engagement\Features\Subscriptions\Api\WritesSubscriptionRecords;
use AIArmada\Engagement\Features\Subscriptions\Queries\ReadSubscriptionStateQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(WritesSubscriptionRecords::class, ManageSubscriptionsAction::class);
        $app->bind(ReadsSubscriptionState::class, ReadSubscriptionStateQuery::class);
    }
}
