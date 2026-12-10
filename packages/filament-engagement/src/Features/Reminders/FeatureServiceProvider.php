<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Reminders;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(\AIArmada\FilamentEngagement\Features\Reminders\Extensions\AdminPanelContribution::class, \AIArmada\FilamentEngagement\Contracts\AdminPanelContribution::class);

        $app->bind(Api\ReminderResourceAccess::class, Queries\ReminderResourceAuthorization::class);
    }
}
