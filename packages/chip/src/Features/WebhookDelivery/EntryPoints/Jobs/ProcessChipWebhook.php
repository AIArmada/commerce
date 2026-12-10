<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Jobs;

use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Support\ChipWebhookOwnerResolver;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ProcessWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\WebhookClient\Jobs\ProcessWebhookJob;
use Throwable;

class ProcessChipWebhook extends ProcessWebhookJob
{
    private ?Model $resolvedOwner = null;

    public function handle(): void
    {
        app(ProcessWebhookCall::class)->process(
            webhookCallId: (int) $this->webhookCall->getKey(),
            processEvent: function (string $eventType, array $payload): void {
                $this->processEvent($eventType, $payload);
            },
            extractEventId: fn (array $payload): ?string => $this->extractEventId($payload),
            extractOwner: fn (array $payload): array => $this->extractOwner($payload),
            claimAttributes: fn (WebhookCallRecord $record, string $eventType, array $payload): array => $this->claimAttributes($record, $eventType, $payload),
            outcomeAttributes: fn (?Throwable $error, float $processingTimeMs): array => $this->outcomeAttributes($error, $processingTimeMs),
        );
    }

    /** @param  array<string, mixed>  $payload */
    protected function processEvent(string $eventType, array $payload): void
    {
        $result = app(DispatchChipWebhookAction::class)->execute($eventType, $payload, $this->resolvedOwner);

        if ($result->isFailed()) {
            throw new RuntimeException($result->message ?? 'CHIP webhook dispatch failed.');
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{0: string|null, 1: string|null}
     */
    protected function extractOwner(array $payload): array
    {
        $this->resolvedOwner = $this->resolveOwner($payload);

        if (OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled && $this->resolvedOwner === null) {
            throw new RuntimeException('Owner resolution failed');
        }

        return $this->resolvedOwner instanceof Model
            ? [$this->resolvedOwner->getMorphClass(), (string) $this->resolvedOwner->getKey()]
            : [null, null];
    }

    /** @param  array<string, mixed>  $payload */
    private function resolveOwner(array $payload): ?Model
    {
        if (! OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            return null;
        }

        $ownerType = $payload['__owner_type'] ?? null;
        $ownerId = $payload['__owner_id'] ?? null;
        $hasTuple = $ownerType !== null || $ownerId !== null;
        $brandOwner = ChipWebhookOwnerResolver::resolveFromPayload($payload);

        if ($brandOwner instanceof Model) {
            if ($hasTuple && ($ownerType !== $brandOwner->getMorphClass()
                || (! is_string($ownerId) && ! is_int($ownerId))
                || (string) $ownerId !== (string) $brandOwner->getKey())) {
                throw new RuntimeException('Owner metadata does not match the trusted brand owner.');
            }

            return $brandOwner;
        }

        if (config('chip.owner.webhook_brand_id_map', []) !== []) {
            return null;
        }

        return is_string($ownerType) && (is_string($ownerId) || is_int($ownerId))
            ? OwnerContext::fromTypeAndId($ownerType, $ownerId)
            : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function claimAttributes(WebhookCallRecord $call, string $eventType, array $payload): array
    {
        if (! config('chip.webhooks.store_webhooks', true)) {
            return ['verified' => true, 'processed' => false];
        }

        return [
            'verified' => true,
            'processed' => false,
            'last_error' => null,
            'processing_time_ms' => null,
            'title' => Str::limit('Incoming: ' . $eventType, 100, ''),
            'events' => json_encode([$eventType], JSON_THROW_ON_ERROR),
            'callback' => Str::limit((string) ($call->url ?? ''), 500, ''),
            'created_on' => is_numeric($payload['created_on'] ?? null) ? (int) $payload['created_on'] : time(),
            'updated_on' => is_numeric($payload['updated_on'] ?? null) ? (int) $payload['updated_on'] : time(),
        ];
    }

    /** @return array<string, mixed> */
    protected function outcomeAttributes(?Throwable $error, float $processingTimeMs): array
    {
        if (! config('chip.webhooks.store_webhooks', true)) {
            return ['verified' => true, 'processed' => $error === null, 'last_error' => $error !== null ? Str::limit($error->getMessage(), 2000) : null];
        }

        return [
            'verified' => true,
            'processed' => $error === null,
            'processing_time_ms' => $processingTimeMs,
            'last_error' => $error !== null ? Str::limit($error->getMessage(), 2000) : null,
        ];
    }

    /**
     * Derive the provider identity; owner scope is enforced by the shared claim.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function extractEventId(array $payload): ?string
    {
        $explicitId = $payload['event_id'] ?? null;
        $resourceId = $payload['id'] ?? null;

        if (is_scalar($explicitId) && (string) $explicitId !== '') {
            $eventId = (string) $explicitId;
        } elseif (is_scalar($resourceId) && (string) $resourceId !== '') {
            $status = $payload['status'] ?? null;
            $timestamp = $payload['updated_on'] ?? $payload['created_on'] ?? null;
            $eventId = hash('sha256', serialize([
                (string) $resourceId,
                is_scalar($status) ? (string) $status : '',
                is_scalar($timestamp) ? (string) $timestamp : '',
            ]));
        } else {
            return null;
        }

        return $eventId;
    }
}
