<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Invitations;

use AIArmada\FilamentFeedback\Contracts\AdminPanelContribution;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(Extensions\AdminPanelContribution::class, AdminPanelContribution::class);
    }
}
