<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Actions;

use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use AIArmada\Chip\Data\WebhookResult;
use AIArmada\Chip\Features\WebhookDelivery\Models\Webhook;
use AIArmada\CommerceSupport\Features\Webhooks\Actions\ProcessWebhookCallAction;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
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
    ) {}

    public function shouldRetry(Webhook $webhook): bool
    {
        if ($webhook->event_type === null || $webhook->processed_at !== null) {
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
        $retryOwner = OwnerContext::resolve();

        if (OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            OwnerContext::assertResolvedOrExplicitGlobal($retryOwner);
        }

        $executeRetry = function () use ($webhook, $retryOwner): WebhookResult {
            $claimed = DB::transaction(function () use ($webhook): ?Webhook {
                $current = Webhook::query()->forOwner(OwnerContext::CURRENT, false)->whereNotNull('event_type')->lockForUpdate()->find($webhook->getKey());

                if (! $current instanceof Webhook || ! $this->shouldRetry($current) || ! $this->isEligibleForRetry($current, CarbonImmutable::now())) {
                    return null;
                }

                $current->forceFill([
                    'status' => 'processing',
                    'claim_token' => (string) Str::uuid(),
                    'retry_count' => $current->retry_count + 1,
                    'last_retry_at' => CarbonImmutable::now(),
                ])->save();

                return $current;
            });

            if ($claimed === null) {
                return WebhookResult::skipped('Webhook is no longer eligible for retry.');
            }

            $webhook = $claimed;
            $startedAt = hrtime(true);

            try {
                $payload = is_array($webhook->payload) ? $webhook->payload : [];
                $eventType = $webhook->event_type;

                if ($eventType === null || $eventType === '') {
                    throw new InvalidArgumentException('Webhook event type is missing.');
                }

                $result = $this->dispatchAction->execute($eventType, $payload, $retryOwner ?? null);

                $elapsed = (hrtime(true) - $startedAt) / 1_000_000;
                $message = Str::limit($result->message ?? 'Webhook dispatch failed.', 2000);
                $saved = ProcessWebhookCallAction::finishClaim($webhook, $result->isFailed() ? [
                    'status' => 'failed',
                    'processed' => false,
                    'failed_at' => CarbonImmutable::now(),
                    'last_error' => $message,
                    'exception' => ['class' => WebhookResult::class, 'message' => $message],
                    'processing_time_ms' => $elapsed,
                ] : [
                    'status' => 'processed',
                    'processed' => true,
                    'processed_at' => CarbonImmutable::now(),
                    'failed_at' => null,
                    'last_error' => null,
                    'exception' => null,
                    'processing_time_ms' => $elapsed,
                ]);

                if (! $saved) {
                    return WebhookResult::skipped('Webhook claim has been superseded.');
                }

                return $result;

            } catch (Throwable $e) {
                $message = Str::limit($e->getMessage(), 2000);
                $saved = ProcessWebhookCallAction::finishClaim($webhook, [
                    'status' => 'failed',
                    'processed' => false,
                    'failed_at' => CarbonImmutable::now(),
                    'last_error' => $message,
                    'exception' => ['class' => $e::class, 'message' => $message],
                    'processing_time_ms' => (hrtime(true) - $startedAt) / 1_000_000,
                ]);

                if (! $saved) {
                    return WebhookResult::skipped('Webhook claim has been superseded.');
                }

                return WebhookResult::failed($e->getMessage());
            }
        };

        return $executeRetry();
    }

    /**
     * @return Collection<int, Webhook>
     */
    public function getRetryableWebhooks(int $limit = 100): Collection
    {
        $now = CarbonImmutable::now();
        $maxAttempts = count($this->backoffSchedule);
        $backoffSchedule = $this->backoffSchedule;
        $staleCutoff = $now->subMinutes(self::STALE_PROCESSING_MINUTES);

        return Webhook::query()
            ->forOwner(OwnerContext::CURRENT, false)
            ->whereNotNull('event_type')
            ->where('retry_count', '<', $maxAttempts)
            ->where(function ($query) use ($now, $maxAttempts, $backoffSchedule, $staleCutoff): void {
                $query->where('status', 'failed')
                    ->where(function ($query) use ($now, $maxAttempts, $backoffSchedule): void {
                        // Never retried: eligible immediately.
                        $query->whereNull('last_retry_at');

                        // Otherwise the backoff delay depends on the attempt count,
                        // so compare last_retry_at against one cutoff per count.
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
            })
            ->orderBy('id')
            ->limit(max(0, $limit))
            ->get();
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
            && $updatedAt->lessThan(CarbonImmutable::now()->subMinutes(self::STALE_PROCESSING_MINUTES));
    }

    private function isEligibleForRetry(Webhook $webhook, CarbonImmutable $now): bool
    {
        if ($webhook->status === 'processing') {
            return $this->isStaleProcessingClaim($webhook);
        }

        if ($webhook->last_retry_at === null) {
            return true;
        }

        $nextEligibleAt = CarbonImmutable::parse($webhook->last_retry_at)
            ->addSeconds($this->getNextRetryDelay($webhook));

        return $nextEligibleAt->lessThanOrEqualTo($now);
    }
}
