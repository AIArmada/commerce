<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\EntryPoints;

use Illuminate\Http\Request;
use Spatie\WebhookClient\WebhookProfile\WebhookProfile;

class CommerceWebhookProfile implements WebhookProfile
{
    public function shouldProcess(Request $request): bool
    {
        return true;
    }
}
