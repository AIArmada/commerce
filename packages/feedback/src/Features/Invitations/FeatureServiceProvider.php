<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Invitations;

use AIArmada\Feedback\Features\Invitations\Actions\ManageInvitationLifecycleAction;
use AIArmada\Feedback\Features\Invitations\Api\ManagesInvitationLifecycle;
use AIArmada\Feedback\Features\Invitations\Models\FeedbackInvitation;
use AIArmada\Feedback\Features\Invitations\Policies\FeedbackInvitationPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(ManagesInvitationLifecycle::class, ManageInvitationLifecycleAction::class);
        Gate::policy(FeedbackInvitation::class, FeedbackInvitationPolicy::class);
    }
}
