<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Webhooks;

use AIArmada\Affiliates\Features\Webhooks\Actions\EnqueueWebhook;
use AIArmada\Affiliates\Features\Webhooks\Api\WebhookApi;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(WebhookApi::class, EnqueueWebhook::class);
    }
}
