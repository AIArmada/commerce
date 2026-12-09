<?php

declare(strict_types=1);

namespace AIArmada\Chip\Events;

use AIArmada\Chip\Enums\WebhookEventType;

final class PurchasePaid extends PurchaseEvent
{
    public function eventType(): WebhookEventType
    {
        return WebhookEventType::PurchasePaid;
    }

    public function getNetAmount(): int
    {
        return $this->purchase->payment?->getNetAmountInCents() ?? $this->getAmount();
    }

    public function getFeeAmount(): int
    {
        return $this->purchase->payment?->getFeeAmountInCents() ?? 0;
    }
}
