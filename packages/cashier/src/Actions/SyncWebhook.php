<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Actions;

use AIArmada\Cashier\Facades\Cashier;
use AIArmada\Cashier\Support\ActionGuard;
use Lorisleiva\Actions\Concerns\AsAction;
use Symfony\Component\HttpFoundation\HeaderBag;

final readonly class SyncWebhook
{
    use AsAction;

    /**
     * Sync an inbound webhook request through the gateway.
     *
     * The raw request body is mandatory. The gateway verifies its signature
     * before decoding or dispatching any payload content.
     *
     * @param  array<string, mixed>|HeaderBag  $headers
     */
    public function handle(string $gateway, string $rawPayload, array | HeaderBag $headers = []): mixed
    {
        ActionGuard::nonEmptyString($rawPayload, 'webhook payload');

        $gatewayName = ActionGuard::gatewayName($gateway);

        return Cashier::gateway($gatewayName)->handleWebhook(
            $rawPayload,
            $headers instanceof HeaderBag ? $headers->all() : $headers,
        );
    }
}
