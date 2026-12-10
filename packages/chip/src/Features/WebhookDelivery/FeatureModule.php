<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery;

use AIArmada\Chip\Features\WebhookDelivery\Actions\WebhooksApi;
use AIArmada\Chip\Features\WebhookDelivery\Api\PublicKeyCache;
use AIArmada\Chip\Features\WebhookDelivery\Api\WebhookRegistrationOperations;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\CleanWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\RetryWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Jobs\ProcessChipWebhook;
use AIArmada\Chip\Features\WebhookDelivery\Persistence\CachePublicKey;
use AIArmada\Chip\Features\WebhookDelivery\Support\WebhookOwnerBatchRunner;
use AIArmada\Chip\Platform\FeatureModule as FeatureModuleContract;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookProviderRegistry;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $defaultStore = config('cache.default');
        $stores = config('cache.stores', []);

        if (is_array($stores)
            && ! isset($stores['chip-webhook-public-keys'])
            && is_string($defaultStore)
            && isset($stores[$defaultStore])
            && is_array($stores[$defaultStore])) {
            $stores['chip-webhook-public-keys'] = $stores[$defaultStore];
            config(['cache.stores' => $stores]);
        }

        $app->bind(WebhookRegistrationOperations::class, WebhooksApi::class);
        $app->bind(PublicKeyCache::class, CachePublicKey::class);
        $app->singleton(WebhookOwnerBatchRunner::class);

        $registerWebhookProvider = static function (WebhookProviderRegistry $registry): void {
            $registry->register('chip.webhook', 'chip.owner');
        };

        if ($app->bound(WebhookProviderRegistry::class)) {
            $registerWebhookProvider($app->make(WebhookProviderRegistry::class));
        }

        $app->afterResolving(WebhookProviderRegistry::class, $registerWebhookProvider);

        $configs = config('webhook-client.configs', []);

        if (is_array($configs)) {
            foreach ($configs as $index => $existingConfig) {
                if (is_array($existingConfig) && ($existingConfig['name'] ?? null) === 'chip.webhook') {
                    $configs[$index]['process_webhook_job'] ??= ProcessChipWebhook::class;
                }
            }

            config(['webhook-client.configs' => $configs]);
        }
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                RetryWebhooksCommand::class,
                CleanWebhooksCommand::class,
            ]);
        });
    }
}
