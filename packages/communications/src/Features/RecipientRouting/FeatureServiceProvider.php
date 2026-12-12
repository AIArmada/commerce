<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting;

use AIArmada\Communications\Contracts\DestinationResolver;
use AIArmada\Communications\Features\RecipientRouting\Models\CommunicationPreference;
use AIArmada\Communications\Features\RecipientRouting\Policies\CommunicationPreferencePolicy;
use AIArmada\Communications\Features\RecipientRouting\Queries\CommunicationDestinationResolver;
use AIArmada\Communications\Features\RecipientRouting\Queries\PreferenceAuditModelResolver;
use AIArmada\Communications\Runtime\PreferenceAuditModel;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(DestinationResolver::class, CommunicationDestinationResolver::class);
        $this->app->bind(PreferenceAuditModel::class, PreferenceAuditModelResolver::class);
    }

    public function boot(): void
    {
        Gate::policy(CommunicationPreference::class, CommunicationPreferencePolicy::class);
    }
}
