<?php

declare(strict_types=1);

namespace AIArmada\Chip\Webhooks\Handlers;

use AIArmada\Chip\Data\EnrichedWebhookPayload;
use AIArmada\Chip\Data\WebhookResult;

interface WebhookHandler
{
    public function handle(EnrichedWebhookPayload $payload): WebhookResult;
}
