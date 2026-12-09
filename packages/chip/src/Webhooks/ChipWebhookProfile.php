<?php

declare(strict_types=1);

namespace AIArmada\Chip\Webhooks;

use AIArmada\Chip\Enums\WebhookEventType;
use AIArmada\CommerceSupport\Features\Webhooks\EntryPoints\CommerceWebhookProfile;
use Illuminate\Http\Request;

class ChipWebhookProfile extends CommerceWebhookProfile
{
    public function shouldProcess(Request $request): bool
    {
        $eventType = $request->input('event_type');

        return is_string($eventType) && WebhookEventType::tryFrom($eventType) !== null;
    }
}
