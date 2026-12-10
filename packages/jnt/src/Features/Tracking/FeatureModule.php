<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking;

use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookProviderRegistry;
use AIArmada\Jnt\Contracts\StatusMappingStrategyInterface;
use AIArmada\Jnt\Contracts\TrackingReader;
use AIArmada\Jnt\Features\Tracking\Actions\JntTrackingService;
use AIArmada\Jnt\Features\Tracking\Api\DeleteOrderTracking;
use AIArmada\Jnt\Features\Tracking\Api\ReadLatestTrackingScan;
use AIArmada\Jnt\Features\Tracking\Api\ReadTrackingStatus;
use AIArmada\Jnt\Features\Tracking\Api\StoreTrackingEvents;
use AIArmada\Jnt\Features\Tracking\Api\TrackingApi;
use AIArmada\Jnt\Features\Tracking\Api\TrackingPollCache;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Commands\WebhookTestCommand;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Jobs\ProcessJntWebhook;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Webhooks\JntSpatieSignatureValidator;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Webhooks\JntWebhookProfile;
use AIArmada\Jnt\Features\Tracking\EntryPoints\Webhooks\JntWebhookResponse;
use AIArmada\Jnt\Features\Tracking\Persistence\OrderTrackingCleanup;
use AIArmada\Jnt\Features\Tracking\Persistence\TrackingEventWriter;
use AIArmada\Jnt\Features\Tracking\Persistence\TrackingPollCacheStore;
use AIArmada\Jnt\Features\Tracking\Queries\EloquentTrackingApi;
use AIArmada\Jnt\Features\Tracking\Queries\LatestTrackingScan;
use AIArmada\Jnt\Features\Tracking\Support\JntStatusMapper;
use AIArmada\Jnt\Features\Tracking\Support\WebhookService;
use AIArmada\Jnt\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\Jnt\Services\JntExpressService;
use AIArmada\Jnt\Support\StatusMappingStrategyRegistry;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;
use Spatie\WebhookClient\Models\WebhookCall;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(StoreTrackingEvents::class, TrackingEventWriter::class);
        $app->bind(TrackingApi::class, EloquentTrackingApi::class);
        $app->bind(ReadLatestTrackingScan::class, LatestTrackingScan::class);
        $app->bind(DeleteOrderTracking::class, OrderTrackingCleanup::class);
        $app->bind(TrackingPollCache::class, TrackingPollCacheStore::class);
        $app->bind(WebhookService::class, fn (Application $app): WebhookService => new WebhookService(
            privateKey: $app->make('config')->get('jnt.private_key'),
        ));
        $app->singleton(JntStatusMapper::class, fn (): JntStatusMapper => new JntStatusMapper);
        $app->alias(JntStatusMapper::class, 'jnt.status-mapper');
        $app->bind(StatusMappingStrategyInterface::class, fn (Application $app): StatusMappingStrategyInterface => $app->make(JntStatusMapper::class));
        $app->singleton(StatusMappingStrategyRegistry::class, function (): StatusMappingStrategyRegistry {
            $registry = new StatusMappingStrategyRegistry;

            $registry->register(app(JntStatusMapper::class));

            return $registry;
        });
        $app->bind(JntTrackingService::class, fn (Application $app): JntTrackingService => new JntTrackingService(
            expressService: $app->make(JntExpressService::class),
            statusMapper: $app->make(JntStatusMapper::class),
        ));
        $app->alias(JntTrackingService::class, 'jnt.tracking');
        $app->bind(ReadTrackingStatus::class, fn (Application $app): ReadTrackingStatus => $app->make(JntTrackingService::class));
        $app->bind(TrackingReader::class, fn (Application $app): TrackingReader => $app->make(JntTrackingService::class));

        $registerWebhookProvider = static function (WebhookProviderRegistry $registry): void {
            $registry->register('jnt.webhooks.status', 'jnt.owner');
        };

        if ($app->bound(WebhookProviderRegistry::class)) {
            $registerWebhookProvider($app->make(WebhookProviderRegistry::class));
        }

        $app->afterResolving(WebhookProviderRegistry::class, $registerWebhookProvider);

        $this->configureSpatieWebhookClient();
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                WebhookTestCommand::class,
            ]);
        });
    }

    private function configureSpatieWebhookClient(): void
    {
        if (! config('jnt.webhooks.enabled', true)) {
            return;
        }

        if (! class_exists(WebhookCall::class)) {
            return;
        }

        $configName = 'jnt.webhooks.status';

        $configs = config('webhook-client.configs', []);

        if (! is_array($configs)) {
            $configs = [];
        }

        $configs = array_values(array_filter($configs, static function (mixed $existingConfig): bool {
            if (! is_array($existingConfig)) {
                return false;
            }

            $processWebhookJob = $existingConfig['process_webhook_job'] ?? null;

            return is_string($processWebhookJob) && $processWebhookJob !== '';
        }));

        foreach ($configs as $existingConfig) {
            if (is_array($existingConfig) && ($existingConfig['name'] ?? null) === $configName) {
                return;
            }
        }

        $configs[] = [
            'name' => $configName,
            'signing_secret' => (string) config('jnt.private_key', ''),
            'signature_header_name' => 'digest',
            'signature_validator' => JntSpatieSignatureValidator::class,
            'webhook_profile' => JntWebhookProfile::class,
            'webhook_response' => JntWebhookResponse::class,
            'webhook_model' => WebhookCall::class,
            'store_headers' => [
                'digest',
            ],
            'process_webhook_job' => ProcessJntWebhook::class,
        ];

        config([
            'webhook-client.configs' => $configs,
        ]);
    }
}
