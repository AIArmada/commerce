<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery;

use AIArmada\Chip\Features\WebhookDelivery\Actions\WebhooksApi;
use AIArmada\Chip\Features\WebhookDelivery\Api\PublicKeyCache;
use AIArmada\Chip\Features\WebhookDelivery\Api\WebhookRegistrationOperations;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\CleanWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\RetryWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\Persistence\CachePublicKey;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WebhookRegistrationOperations::class, WebhooksApi::class);
        $this->app->bind(PublicKeyCache::class, CachePublicKey::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CleanWebhooksCommand::class,
                RetryWebhooksCommand::class,
            ]);
        }
    }
}
