<?php

declare(strict_types=1);

namespace AIArmada\Chip\Events;

use AIArmada\Chip\Enums\WebhookEventType;

/**
 * Event fired when a purchase payment fails.
 */
final class PurchasePaymentFailure extends PurchaseEvent
{
    public function eventType(): WebhookEventType
    {
        return WebhookEventType::PurchasePaymentFailure;
    }

    public function getErrorMessage(): ?string
    {
        $lastAttempt = $this->purchase->transaction_data->getLastAttempt();

        if ($lastAttempt === null) {
            return null;
        }

        return $lastAttempt['error']['message'] ?? null;
    }

    public function getErrorCode(): ?string
    {
        $lastAttempt = $this->purchase->transaction_data->getLastAttempt();

        if ($lastAttempt === null) {
            return null;
        }

        return $lastAttempt['error']['code'] ?? null;
    }
}
