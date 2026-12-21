<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Reminders;

use AIArmada\Engagement\Features\Reminders\Models\Reminder;
use AIArmada\FilamentEngagement\Contracts\AdminPanelContribution;
use AIArmada\FilamentEngagement\Features\Reminders\EntryPoints\Filament\Policies\ReminderPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);

        $app->bind(Api\ReminderResourceAccess::class, Queries\ReminderResourceAuthorization::class);
    }

    public function boot(): void
    {
        Gate::policy(Reminder::class, ReminderPolicy::class);
    }
}
