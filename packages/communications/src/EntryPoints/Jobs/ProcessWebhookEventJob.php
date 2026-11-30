<?php

declare(strict_types=1);

namespace AIArmada\Communications\EntryPoints\Jobs;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Contracts\IdempotencyLock;
use AIArmada\Communications\Contracts\ProviderEventNormalizer;
use AIArmada\Communications\Data\ProviderEventData;
use AIArmada\Communications\Features\Delivery\Api\ProviderEventProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ProcessWebhookEventJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 60;

    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $provider,
        public readonly array $payload,
        public readonly ?string $ownerId = null,
        public readonly ?string $ownerType = null,
        public readonly ?string $signatureValidatedAt = null,
    ) {}

    public function uniqueId(): string
    {
        return $this->fingerprint();
    }

    public function handle(
        ProviderEventNormalizer $normalizer,
        ProviderEventProcessor $applyAction,
        IdempotencyLock $lock,
    ): void {
        $fingerprint = $this->fingerprint();

        if (! $lock->acquire(
            $fingerprint,
            (int) config('communications.cache.idempotency_ttl', 3600),
        )) {
            return;
        }

        $completed = false;

        try {
            OwnerContext::withOwner(
                OwnerContext::fromTypeAndIdOrFail($this->ownerType, $this->ownerId),
                function () use ($normalizer, $applyAction): void {
                    $eventData = $normalizer->normalize($this->provider, $this->payload);

                    if ($this->signatureValidatedAt !== null) {
                        $eventData = new ProviderEventData(
                            provider: $eventData->provider,
                            providerEventId: $eventData->providerEventId,
                            providerMessageId: $eventData->providerMessageId,
                            eventType: $eventData->eventType,
                            occurredAt: $eventData->occurredAt,
                            communicationId: $eventData->communicationId,
                            deliveryId: $eventData->deliveryId,
                            payload: $eventData->payload,
                            failureCode: $eventData->failureCode,
                            failureMessage: $eventData->failureMessage,
                            signatureValidatedAt: CarbonImmutable::parse($this->signatureValidatedAt),
                        );
                    }

                    $applyAction->process($eventData);
                },
            );

            $completed = true;
        } finally {
            if (! $completed) {
                $lock->release($fingerprint);
            }
        }
    }

    private function fingerprint(): string
    {
        $eventId = $this->payload['id'] ?? $this->payload['event_id'] ?? null;

        if (is_string($eventId) && $eventId !== '') {
            return 'webhook:' . hash('sha256', implode('|', [
                $this->provider,
                $this->ownerType ?? '',
                $this->ownerId ?? '',
                $eventId,
            ]));
        }

        return 'webhook:' . hash('sha256', json_encode([
            'provider' => $this->provider,
            'ownerType' => $this->ownerType,
            'ownerId' => $this->ownerId,
            'payload' => $this->payload,
        ], JSON_THROW_ON_ERROR));
    }
}
