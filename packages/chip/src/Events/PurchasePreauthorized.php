<?php

declare(strict_types=1);

namespace AIArmada\Chip\Events;

use AIArmada\Chip\Enums\WebhookEventType;

final class PurchasePreauthorized extends PurchaseEvent
{
    public function eventType(): WebhookEventType
    {
        return WebhookEventType::PurchasePreauthorized;
    }

    public function savedRecurringToken(): bool
    {
        return $this->purchase->is_recurring_token;
    }
}
