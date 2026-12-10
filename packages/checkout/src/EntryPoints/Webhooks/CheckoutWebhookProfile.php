<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Webhooks;

use AIArmada\CommerceSupport\Features\Webhooks\Api\DecideWebhookProfile;
use Illuminate\Http\Request;
use Spatie\WebhookClient\WebhookProfile\WebhookProfile;

final class CheckoutWebhookProfile implements WebhookProfile
{
    public function shouldProcess(Request $request): bool
    {
        return app(DecideWebhookProfile::class)->shouldProcess($request->all());
    }
}
