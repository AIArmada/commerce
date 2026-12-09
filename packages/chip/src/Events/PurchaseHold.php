<?php

declare(strict_types=1);

namespace AIArmada\Chip\Events;

use AIArmada\Chip\Enums\WebhookEventType;

final class PurchaseHold extends PurchaseEvent
{
    public function eventType(): WebhookEventType
    {
        return WebhookEventType::PurchaseHold;
    }

    public function getHoldAmount(): int
    {
        return $this->getAmount();
    }
}
