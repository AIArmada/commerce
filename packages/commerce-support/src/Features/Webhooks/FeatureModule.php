<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks;

use AIArmada\CommerceSupport\Features\Webhooks\Actions\RetainWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Actions\RetryWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Actions\StoreWebhookCallAction;
use AIArmada\CommerceSupport\Features\Webhooks\Actions\UnlinkWebhookOrderAction;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\StoreWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\UnlinkWebhookOrder;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetention;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetries;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookStats;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookCallQueries;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookStatsQueries;
use AIArmada\CommerceSupport\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(UnlinkWebhookOrder::class, UnlinkWebhookOrderAction::class);
        $app->bind(WebhookRetention::class, RetainWebhookCalls::class);
        $app->bind(WebhookRetries::class, RetryWebhookCalls::class);
        $app->bind(ReadWebhookCalls::class, WebhookCallQueries::class);
        $app->bind(StoreWebhookCall::class, StoreWebhookCallAction::class);
        $app->bind(WebhookStats::class, WebhookStatsQueries::class);
    }

    public function boot(Application $app): void {}
}
