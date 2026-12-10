<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Actions;

use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetries;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final readonly class WebhookRetryManager
{
    private const STALE_PROCESSING_MINUTES = 30;

    private const WEBHOOK_NAME = 'chip.webhook';

    /** @param array<int, int> $backoffSchedule */
    public function __construct(
        private DispatchChipWebhookAction $dispatchAction,
        private WebhookRetries $retries,
        private ReadWebhookCalls $webhookCalls,
        private array $backoffSchedule = [1 => 60, 2 => 300, 3 => 900, 4 => 3600, 5 => 14400],
    ) {
        if ($backoffSchedule === [] || array_keys($backoffSchedule) !== range(1, count($backoffSchedule)) || min($backoffSchedule) < 0) {
            throw new InvalidArgumentException('Webhook retry backoff must contain consecutive attempts with non-negative delays.');
        }
    }

    public function shouldRetry(WebhookCallRecord $webhook): bool
    {
        if ($webhook->eventType === null || $webhook->eventType === '' || $webhook->processedAt !== null) {
            return false;
        }

        if ($webhook->status === 'processing' && $this->isStaleProcessingClaim($webhook)) {
            return $webhook->retryCount < count($this->backoffSchedule);
        }

        if ($webhook->status !== 'failed') {
            return false;
        }

        return $webhook->retryCount < count($this->backoffSchedule);
    }

    public function getNextRetryDelay(WebhookCallRecord $webhook): int
    {
        $nextAttempt = $webhook->retryCount + 1;

        return $this->backoffSchedule[$nextAttempt] ?? $this->backoffSchedule[count($this->backoffSchedule)];
    }

    public function retry(WebhookCallRecord $webhook): WebhookResult
    {
        $scopeEnabled = OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled;
        $retryOwner = $scopeEnabled ? OwnerContext::resolve() : null;

        if ($scopeEnabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($retryOwner);
        }

        $claim = $this->retries->claim(
            self::WEBHOOK_NAME,
            'chip.owner',
            $webhook->id,
            $retryOwner?->getMorphClass(),
            $retryOwner === null ? null : (string) $retryOwner->getKey(),
            $this->backoffSchedule,
            self::STALE_PROCESSING_MINUTES,
        );

        if ($claim === null) {
            return WebhookResult::skipped('Webhook is no longer eligible for retry.');
        }

        $startedAt = hrtime(true);

        try {
            if ($claim->eventType === '') {
                throw new InvalidArgumentException('Webhook event type is missing.');
            }

            $result = $this->dispatchAction->execute($claim->eventType, $claim->payload, $retryOwner);
            $elapsed = (hrtime(true) - $startedAt) / 1_000_000;
            $message = $result->isFailed() ? Str::limit($result->message ?? 'Webhook dispatch failed.', 2000) : null;
            $saved = $this->retries->finish($claim, $result->isFailed() ? WebhookResult::class : null, $message, [
                'processed' => ! $result->isFailed(),
                'last_error' => $message,
                'processing_time_ms' => $elapsed,
            ]);

            return $saved ? $result : WebhookResult::skipped('Webhook claim has been superseded.');
        } catch (Throwable $e) {
            $message = Str::limit($e->getMessage(), 2000);
            $saved = $this->retries->finish($claim, $e::class, $message, [
                'processed' => false,
                'last_error' => $message,
                'processing_time_ms' => (hrtime(true) - $startedAt) / 1_000_000,
            ]);

            return $saved ? WebhookResult::failed($e->getMessage()) : WebhookResult::skipped('Webhook claim has been superseded.');
        }
    }

    /** @return list<WebhookCallRecord> */
    public function getRetryableWebhooks(int $limit = 100): array
    {
        [$ownerType, $ownerId] = $this->currentOwnerTuple();

        return $this->webhookCalls->listRetryable(
            self::WEBHOOK_NAME,
            'chip.owner',
            $ownerType,
            $ownerId,
            $this->backoffSchedule,
            self::STALE_PROCESSING_MINUTES,
            max(0, $limit),
        );
    }

    /** @param array<int, int> $schedule */
    public function withBackoffSchedule(array $schedule): self
    {
        return new self($this->dispatchAction, $this->retries, $this->webhookCalls, $schedule);
    }

    /** @return array{0: string|null, 1: string|null} */
    private function currentOwnerTuple(): array
    {
        $scope = OwnerScopeConfigFactory::fromConfig('chip.owner');

        if (! $scope->enabled) {
            return [null, null];
        }

        $owner = OwnerContext::resolveConfigured($scope);

        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return [$owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey()];
    }

    private function isStaleProcessingClaim(WebhookCallRecord $webhook): bool
    {
        return $webhook->updatedAt !== null
            && $webhook->updatedAt->lessThanOrEqualTo(CarbonImmutable::now()->subMinutes(self::STALE_PROCESSING_MINUTES));
    }
}
