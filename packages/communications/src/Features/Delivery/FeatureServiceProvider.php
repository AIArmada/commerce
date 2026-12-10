<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery;

use AIArmada\Communications\Features\Delivery\Actions\ApplyProviderEventAction;
use AIArmada\Communications\Features\Delivery\Actions\CleanupDeliveryDependents;
use AIArmada\Communications\Features\Delivery\Actions\ManageScheduledDeliveries;
use AIArmada\Communications\Features\Delivery\Actions\PruneDeliveryData;
use AIArmada\Communications\Features\Delivery\Actions\RecordDeliveryTrackingEvent;
use AIArmada\Communications\Features\Delivery\Actions\ReplayWebhookEvent;
use AIArmada\Communications\Features\Delivery\Api\DeliveryDependentsCleaner;
use AIArmada\Communications\Features\Delivery\Api\DeliveryRetention;
use AIArmada\Communications\Features\Delivery\Api\ProviderEventProcessor;
use AIArmada\Communications\Features\Delivery\Api\ScheduledDeliveryLifecycle;
use AIArmada\Communications\Features\Delivery\Api\TrackingDeliveryEvents;
use AIArmada\Communications\Features\Delivery\Api\WebhookReplay;
use AIArmada\Communications\Features\Delivery\Queries\DeliveryRelationModelsResolver;
use AIArmada\Communications\Runtime\DeliveryRelationModels;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TrackingDeliveryEvents::class, RecordDeliveryTrackingEvent::class);
        $this->app->bind(DeliveryRelationModels::class, DeliveryRelationModelsResolver::class);
        $this->app->bind(DeliveryDependentsCleaner::class, CleanupDeliveryDependents::class);
        $this->app->bind(DeliveryRetention::class, PruneDeliveryData::class);
        $this->app->bind(ProviderEventProcessor::class, ApplyProviderEventAction::class);
        $this->app->bind(ScheduledDeliveryLifecycle::class, ManageScheduledDeliveries::class);
        $this->app->bind(WebhookReplay::class, ReplayWebhookEvent::class);
    }
}
