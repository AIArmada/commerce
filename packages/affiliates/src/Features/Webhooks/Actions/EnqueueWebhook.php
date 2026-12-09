<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Webhooks\Actions;

use AIArmada\Affiliates\Features\Webhooks\Api\WebhookApi;
use AIArmada\Affiliates\Features\Webhooks\EntryPoints\Jobs\DispatchAffiliateWebhook;
use AIArmada\Affiliates\Features\Webhooks\Models\AffiliateWebhookDelivery;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use JsonException;

final readonly class EnqueueWebhook implements WebhookApi
{
    /** @param array<string, mixed> $payload */
    public function dispatch(string $type, array $payload): void
    {
        if (! (bool) config('affiliates.events.dispatch_webhooks', false)) {
            return;
        }

        $eventId = (string) Str::uuid();
        $body = [
            'type' => $type,
            'id' => $eventId,
            'data' => $payload,
            'sent_at' => CarbonImmutable::now()->toIso8601String(),
        ];
        $bodyJson = $this->encode($body);
        $secret = config('affiliates.webhooks.signature_secret');

        if (! is_string($secret) || $secret === '') {
            return;
        }

        $signature = hash_hmac('sha256', $bodyJson, $secret);
        $headers = array_filter(
            (array) config('affiliates.webhooks.headers', []),
            static fn (mixed $value, string | int $key): bool => is_string($key) && is_scalar($value) && ! in_array(mb_strtolower($key), ['host', 'content-length', 'transfer-encoding', 'accept', 'content-type', 'x-affiliates-webhook-signature'], true),
            ARRAY_FILTER_USE_BOTH,
        );
        $owner = OwnerContext::resolve();
        $seen = [];

        (new AffiliateWebhookDelivery)->getConnection()->transaction(function () use ($type, $eventId, $bodyJson, $signature, $headers, $owner, $seen): void {
            foreach (Arr::wrap(config("affiliates.webhooks.endpoints.{$type}", [])) as $configuredEndpoint) {
                $endpoint = mb_trim((string) $configuredEndpoint);
                $parts = parse_url($endpoint);

                if ($endpoint === '' || ! is_array($parts) || ! in_array(mb_strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
                    continue;
                }

                $destinationKey = hash('sha256', $endpoint);

                if (isset($seen[$destinationKey])) {
                    continue;
                }

                $seen[$destinationKey] = true;
                $delivery = new AffiliateWebhookDelivery([
                    'event_id' => $eventId,
                    'event_type' => $type,
                    'destination_key' => $destinationKey,
                    'endpoint' => $endpoint,
                    'headers' => $headers,
                    'body_json' => $bodyJson,
                    'signature' => $signature,
                    'status' => 'pending',
                    'max_attempts' => max(1, (int) config('affiliates.webhooks.delivery.max_attempts', 5)),
                    'available_at' => CarbonImmutable::now(),
                ]);
                $delivery->forceFill([
                    'owner_type' => $owner?->getMorphClass(),
                    'owner_id' => $owner?->getKey(),
                ]);
                $delivery->save();

                DispatchAffiliateWebhook::dispatch($delivery->id)->afterCommit();
            }
        });
    }

    /** @param array<string, mixed> $body */
    private function encode(array $body): string
    {
        try {
            return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new JsonException('Affiliate webhook payload could not be encoded.', previous: $exception);
        }
    }
}
