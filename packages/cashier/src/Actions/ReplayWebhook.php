<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Actions;

use AIArmada\Cashier\Contracts\WebhookEventSource;
use AIArmada\Cashier\Exceptions\GatewayRetrievalException;
use AIArmada\Cashier\Facades\Cashier;
use AIArmada\Cashier\Support\ActionGuard;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class ReplayWebhook
{
    use AsAction;

    /**
     * Replay a provider webhook event fetched by ID over the authenticated API.
     */
    public function handle(string $gateway, string $eventId): mixed
    {
        ActionGuard::nonEmptyString($eventId, 'webhook event ID');

        $gatewayName = ActionGuard::gatewayName($gateway);
        $gatewayInstance = Cashier::gateway($gatewayName);

        if (! $gatewayInstance instanceof WebhookEventSource) {
            throw GatewayRetrievalException::create(
                $gatewayName,
                'webhook event',
                $eventId,
                new RuntimeException("Gateway [{$gatewayName}] exposes no event API, so replay-by-ID is unsupported; re-deliver the webhook from the gateway dashboard instead."),
            );
        }

        return $gatewayInstance->replayWebhookEvent($eventId);
    }
}
