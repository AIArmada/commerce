<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms;

use AIArmada\FilamentFeedback\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\FeedbackFormResourceAccess::class, Queries\FeedbackFormResourceAuthorization::class);
    }

    public function boot(Application $app): void {}
}
