<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery;

use AIArmada\Communications\Contracts\CommunicationManager;
use AIArmada\Communications\Contracts\CommunicationRecorder;
use AIArmada\Communications\Contracts\DeliveryFencing;
use AIArmada\Communications\Contracts\NativeNotificationCapture;
use AIArmada\Communications\Features\Delivery\Actions\ApplyProviderEventAction;
use AIArmada\Communications\Features\Delivery\Actions\CaptureNativeNotification;
use AIArmada\Communications\Features\Delivery\Actions\CleanupDeliveryDependents;
use AIArmada\Communications\Features\Delivery\Actions\CommunicationManagerService;
use AIArmada\Communications\Features\Delivery\Actions\ManageScheduledDeliveries;
use AIArmada\Communications\Features\Delivery\Actions\PruneDeliveryData;
use AIArmada\Communications\Features\Delivery\Actions\RecordDeliveryOutcome;
use AIArmada\Communications\Features\Delivery\Actions\RecordDeliveryTrackingEvent;
use AIArmada\Communications\Features\Delivery\Actions\ReplayWebhookEvent;
use AIArmada\Communications\Features\Delivery\Api\DeliveryDependentsCleaner;
use AIArmada\Communications\Features\Delivery\Api\DeliveryRetention;
use AIArmada\Communications\Features\Delivery\Api\ProviderEventProcessor;
use AIArmada\Communications\Features\Delivery\Api\ScheduledDeliveryLifecycle;
use AIArmada\Communications\Features\Delivery\Api\TrackingDeliveryEvents;
use AIArmada\Communications\Features\Delivery\Api\WebhookReplay;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Policies\CommunicationDeliveryPolicy;
use AIArmada\Communications\Features\Delivery\Queries\DeliveryRelationModelsResolver;
use AIArmada\Communications\Features\Delivery\Services\DeliveryFencingService;
use AIArmada\Communications\Runtime\DeliveryRelationModels;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CommunicationManager::class, CommunicationManagerService::class);
        $this->app->singleton(CommunicationRecorder::class, RecordDeliveryOutcome::class);
        $this->app->bind(NativeNotificationCapture::class, CaptureNativeNotification::class);
        $this->app->singleton(DeliveryFencing::class, DeliveryFencingService::class);
        $this->app->bind(TrackingDeliveryEvents::class, RecordDeliveryTrackingEvent::class);
        $this->app->bind(DeliveryRelationModels::class, DeliveryRelationModelsResolver::class);
        $this->app->bind(DeliveryDependentsCleaner::class, CleanupDeliveryDependents::class);
        $this->app->bind(DeliveryRetention::class, PruneDeliveryData::class);
        $this->app->bind(ProviderEventProcessor::class, ApplyProviderEventAction::class);
        $this->app->bind(ScheduledDeliveryLifecycle::class, ManageScheduledDeliveries::class);
        $this->app->bind(WebhookReplay::class, ReplayWebhookEvent::class);
    }

    public function boot(): void
    {
        Gate::policy(CommunicationDelivery::class, CommunicationDeliveryPolicy::class);
    }
}
