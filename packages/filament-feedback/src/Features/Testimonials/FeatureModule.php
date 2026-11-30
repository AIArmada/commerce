<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Testimonials;

use AIArmada\FilamentFeedback\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(Api\FeedbackTestimonialResourceAccess::class, Queries\FeedbackTestimonialResourceAuthorization::class);
    }

    public function boot(Application $app): void {}
}
