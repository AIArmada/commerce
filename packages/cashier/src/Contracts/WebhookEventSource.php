<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Contracts;

interface WebhookEventSource
{
    /**
     * Re-fetch and replay a provider event by ID.
     *
     * The event is fetched over the authenticated gateway API; no unsigned
     * caller-supplied payload is accepted.
     */
    public function replayWebhookEvent(string $eventId): mixed;
}
