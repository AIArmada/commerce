<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Subscriptions;

use AIArmada\Engagement\Features\Subscriptions\Models\Subscription;
use AIArmada\FilamentEngagement\Contracts\AdminPanelContribution;
use AIArmada\FilamentEngagement\Features\Subscriptions\EntryPoints\Filament\Policies\SubscriptionPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $app->bind(Api\SubscriptionResourceAccess::class, Queries\SubscriptionResourceAuthorization::class);
    }

    public function boot(): void
    {
        Gate::policy(Subscription::class, SubscriptionPolicy::class);
    }
}
