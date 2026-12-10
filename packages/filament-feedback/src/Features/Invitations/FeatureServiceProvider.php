<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Invitations;

use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag(\AIArmada\FilamentFeedback\Features\Invitations\Extensions\AdminPanelContribution::class, \AIArmada\FilamentFeedback\Contracts\AdminPanelContribution::class);
    }
}
