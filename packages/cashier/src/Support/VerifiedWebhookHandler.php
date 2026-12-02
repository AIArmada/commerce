<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

use AIArmada\Cashier\Events\WebhookHandled;
use AIArmada\Cashier\Events\WebhookReceived;
use AIArmada\Cashier\Exceptions\Webhook\WebhookVerificationException;
use AIArmada\Chip\Data\WebhookResult;
use Symfony\Component\HttpFoundation\HeaderBag;

final class VerifiedWebhookHandler
{
    /**
     * @param  array<string, mixed>|HeaderBag  $headers
     * @param  callable(string, array<string, mixed>|HeaderBag): bool  $verify
     * @param  callable(array<string, mixed>): mixed  $handle
     * @param  (callable(array<string, mixed>): void)|null  $guard
     */
    public static function handle(
        string $gateway,
        string $rawPayload,
        array | HeaderBag $headers,
        callable $verify,
        callable $handle,
        ?callable $guard = null,
    ): mixed {
        if (! $verify($rawPayload, $headers)) {
            throw WebhookVerificationException::invalidSignature($gateway);
        }

        return self::handleVerified(
            $gateway,
            VerifiedWebhookPayload::decode($gateway, $rawPayload),
            $handle,
            $guard,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  callable(array<string, mixed>): mixed  $handle
     * @param  (callable(array<string, mixed>): void)|null  $guard
     */
    public static function handleVerified(string $gateway, array $payload, callable $handle, ?callable $guard = null): mixed
    {
        if ($guard !== null) {
            $guard($payload);
        }

        WebhookReceived::dispatch($gateway, $payload);

        $result = $handle($payload);

        if ($result !== null && $result !== false && (! $result instanceof WebhookResult || $result->isHandled())) {
            WebhookHandled::dispatch($gateway, $payload);
        }

        return $result;
    }
}
