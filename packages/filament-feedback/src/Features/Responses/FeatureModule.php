<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Responses;

use AIArmada\FilamentFeedback\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\FeedbackResponseResourceAccess::class, Queries\FeedbackResponseResourceAuthorization::class);
    }

    public function boot(Application $app): void {}
}
