<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Actions;

use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetries;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class WebhookRetryManager
{
    private const STALE_PROCESSING_MINUTES = 30;

    /**
     * @var array<int, int> Backoff schedule in seconds: [attempt => delay]
     */
    protected array $backoffSchedule = [
        1 => 60,
        2 => 300,
        3 => 900,
        4 => 3600,
        5 => 14400,
    ];

    public function __construct(
        protected DispatchChipWebhookAction $dispatchAction,
        private readonly WebhookRetries $retries,
    ) {}

    public function shouldRetry(Webhook $webhook): bool
    {
        if ($webhook->event_type === null || $webhook->event_type === '' || $webhook->processed_at !== null) {
            return false;
        }

        if ($webhook->status === 'processing' && $this->isStaleProcessingClaim($webhook)) {
            return $webhook->retry_count < count($this->backoffSchedule);
        }

        if ($webhook->status !== 'failed') {
            return false;
        }

        return $webhook->retry_count < count($this->backoffSchedule);
    }

    public function getNextRetryDelay(Webhook $webhook): int
    {
        $nextAttempt = $webhook->retry_count + 1;

        return $this->backoffSchedule[$nextAttempt] ?? (int) end($this->backoffSchedule);
    }

    public function retry(Webhook $webhook): WebhookResult
    {
        $scopeEnabled = OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled;
        $retryOwner = $scopeEnabled ? OwnerContext::resolve() : null;

        if ($scopeEnabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($retryOwner);
        }

        $claim = $this->retries->claim(
            Webhook::WEBHOOK_NAME,
            'chip.owner',
            (int) $webhook->getKey(),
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

    /**
     * @return Collection<int, Webhook>
     */
    public function getRetryableWebhooks(int $limit = 100): Collection
    {
        return $this->applyRetryableScope(Webhook::query()->forOwner(OwnerContext::CURRENT, false))
            ->orderBy('id')
            ->limit(max(0, $limit))
            ->get();
    }

    /**
     * @param  Builder<Webhook>  $query
     * @return Builder<Webhook>
     */
    public function applyRetryableScope(Builder $query): Builder
    {
        $now = CarbonImmutable::now();
        $maxAttempts = count($this->backoffSchedule);
        $backoffSchedule = $this->backoffSchedule;
        $staleCutoff = $now->subMinutes(self::STALE_PROCESSING_MINUTES);

        return $query
            ->whereNotNull('event_type')
            ->where('event_type', '!=', '')
            ->whereNull('processed_at')
            ->where('retry_count', '<', $maxAttempts)
            ->where(function ($query) use ($now, $maxAttempts, $backoffSchedule, $staleCutoff): void {
                $query->where('status', 'failed')
                    ->where(function ($query) use ($now, $maxAttempts, $backoffSchedule): void {
                        $query->whereNull('last_retry_at');

                        for ($retryCount = 0; $retryCount < $maxAttempts; $retryCount++) {
                            $delay = $backoffSchedule[$retryCount + 1] ?? end($backoffSchedule);
                            $cutoff = $now->subSeconds(max(0, (int) $delay));

                            $query->orWhere(function ($query) use ($retryCount, $cutoff): void {
                                $query->where('retry_count', $retryCount)
                                    ->where('last_retry_at', '<=', $cutoff);
                            });
                        }
                    });

                $query->orWhere(function ($query) use ($staleCutoff): void {
                    $query->where('status', 'processing')
                        ->where('updated_at', '<=', $staleCutoff);
                });
            });
    }

    /**
     * @param  array<int, int>  $schedule
     */
    public function setBackoffSchedule(array $schedule): self
    {
        if ($schedule === [] || array_keys($schedule) !== range(1, count($schedule)) || min($schedule) < 0) {
            throw new InvalidArgumentException('Webhook retry backoff must contain consecutive attempts with non-negative delays.');
        }

        $this->backoffSchedule = $schedule;

        return $this;
    }

    private function isStaleProcessingClaim(Webhook $webhook): bool
    {
        $updatedAt = $webhook->getAttribute('updated_at');

        if (! $updatedAt instanceof CarbonImmutable) {
            $updatedAt = $updatedAt === null ? null : CarbonImmutable::parse($updatedAt);
        }

        return $updatedAt instanceof CarbonImmutable
            && $updatedAt->lessThanOrEqualTo(CarbonImmutable::now()->subMinutes(self::STALE_PROCESSING_MINUTES));
    }
}
