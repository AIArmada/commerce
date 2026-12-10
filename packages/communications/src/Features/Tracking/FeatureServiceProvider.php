<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Tracking;

use AIArmada\Communications\Features\Tracking\Actions\DeleteDeliveryTrackingTokens;
use AIArmada\Communications\Features\Tracking\Api\DeliveryTrackingCleaner;
use AIArmada\Communications\Features\Tracking\Queries\TrackingRelationModelResolver;
use AIArmada\Communications\Runtime\TrackingRelationModel;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TrackingRelationModel::class, TrackingRelationModelResolver::class);
        $this->app->bind(DeliveryTrackingCleaner::class, DeleteDeliveryTrackingTokens::class);
    }
}
