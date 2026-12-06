<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks;

use AIArmada\CommerceSupport\Features\Webhooks\Actions\RetainWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Actions\UnlinkWebhookOrderAction;
use AIArmada\CommerceSupport\Features\Webhooks\Api\UnlinkWebhookOrder;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetention;
use AIArmada\CommerceSupport\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {
        $app->bind(UnlinkWebhookOrder::class, UnlinkWebhookOrderAction::class);
        $app->bind(WebhookRetention::class, RetainWebhookCalls::class);
    }

    public function boot(Application $app): void {}
}
