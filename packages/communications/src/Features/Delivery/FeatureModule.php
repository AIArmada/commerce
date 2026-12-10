<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery;

use AIArmada\Communications\Contracts\CommunicationManager;
use AIArmada\Communications\Contracts\CommunicationRecorder;
use AIArmada\Communications\Contracts\DeliveryFencing;
use AIArmada\Communications\Contracts\IdempotencyLock;
use AIArmada\Communications\Contracts\NativeNotificationCapture;
use AIArmada\Communications\Features\Delivery\Actions\ApplyProviderEventAction;
use AIArmada\Communications\Features\Delivery\Actions\CaptureNativeNotification;
use AIArmada\Communications\Features\Delivery\Actions\CleanupDeliveryDependents;
use AIArmada\Communications\Features\Delivery\Actions\CommunicationManagerService;
use AIArmada\Communications\Features\Delivery\Actions\DeliveryFencingService;
use AIArmada\Communications\Features\Delivery\Actions\IdempotencyLockService;
use AIArmada\Communications\Features\Delivery\Actions\ManageScheduledDeliveries;
use AIArmada\Communications\Features\Delivery\Actions\PruneDeliveryData;
use AIArmada\Communications\Features\Delivery\Actions\RecordDeliveryOutcome;
use AIArmada\Communications\Features\Delivery\Actions\RecordDeliveryTrackingEvent;
use AIArmada\Communications\Features\Delivery\Actions\ReplayWebhookEvent;
use AIArmada\Communications\Features\Delivery\Api\DeliveryApi;
use AIArmada\Communications\Features\Delivery\Api\DeliveryDependentsCleaner;
use AIArmada\Communications\Features\Delivery\Api\DeliveryRetention;
use AIArmada\Communications\Features\Delivery\Api\ProviderEventProcessor;
use AIArmada\Communications\Features\Delivery\Api\ScheduledDeliveryLifecycle;
use AIArmada\Communications\Features\Delivery\Api\TrackingDeliveryEvents;
use AIArmada\Communications\Features\Delivery\Api\WebhookReplay;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Policies\CommunicationDeliveryPolicy;
use AIArmada\Communications\Features\Delivery\Queries\EloquentDeliveryApi;
use AIArmada\Communications\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $configuredStore = config('communications.cache.idempotency_store', config('cache.default', 'array'));
        $stores = config('cache.stores', []);

        if (is_array($stores)
            && ! isset($stores['communications-idempotency'])
            && is_string($configuredStore)
            && isset($stores[$configuredStore])
            && is_array($stores[$configuredStore])) {
            $stores['communications-idempotency'] = $stores[$configuredStore];
            config(['cache.stores' => $stores]);
        }

        $app->singleton(IdempotencyLock::class, IdempotencyLockService::class);
        $app->bind(TrackingDeliveryEvents::class, RecordDeliveryTrackingEvent::class);
        $app->bind(DeliveryDependentsCleaner::class, CleanupDeliveryDependents::class);
        $app->bind(DeliveryRetention::class, PruneDeliveryData::class);
        $app->bind(ProviderEventProcessor::class, ApplyProviderEventAction::class);
        $app->bind(ScheduledDeliveryLifecycle::class, ManageScheduledDeliveries::class);
        $app->bind(WebhookReplay::class, ReplayWebhookEvent::class);
        $app->bind(DeliveryApi::class, EloquentDeliveryApi::class);
        $app->singleton(CommunicationManager::class, CommunicationManagerService::class);
        $app->bind(NativeNotificationCapture::class, CaptureNativeNotification::class);
        $app->singleton(CommunicationRecorder::class, RecordDeliveryOutcome::class);
        $app->singleton(DeliveryFencing::class, DeliveryFencingService::class);
    }

    public function boot(Application $app): void
    {
        Gate::policy(CommunicationDelivery::class, CommunicationDeliveryPolicy::class);
    }
}
