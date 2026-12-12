<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Enrollment;

use AIArmada\Rewards\Features\Enrollment\Api\RewardEnrollmentConsentApi;
use AIArmada\Rewards\Features\Enrollment\Queries\RewardEnrollmentConsentQuery;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(RewardEnrollmentConsentApi::class, RewardEnrollmentConsentQuery::class);
    }
}
