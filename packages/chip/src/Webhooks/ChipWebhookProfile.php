<?php

declare(strict_types=1);

namespace AIArmada\Chip\Webhooks;

use AIArmada\Chip\Enums\WebhookEventType;
use Illuminate\Http\Request;
use Spatie\WebhookClient\WebhookProfile\WebhookProfile;

class ChipWebhookProfile implements WebhookProfile
{
    public function shouldProcess(Request $request): bool
    {
        $eventType = $request->input('event_type');

        return is_string($eventType) && WebhookEventType::tryFrom($eventType) !== null;
    }
}
