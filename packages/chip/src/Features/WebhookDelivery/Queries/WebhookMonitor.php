<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Queries;

use AIArmada\Chip\Data\WebhookHealth;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookStats;
use Carbon\CarbonImmutable;

class WebhookMonitor
{
    private const WEBHOOK_NAME = 'chip.webhook';

    public function getHealth(?CarbonImmutable $since = null): WebhookHealth
    {
        $since ??= CarbonImmutable::now()->subDay();

        $stats = $this->stats()->health(self::WEBHOOK_NAME, $since);

        return WebhookHealth::fromStats(
            total: $stats->total,
            processed: $stats->processed,
            failed: $stats->failed,
            pending: $stats->pending,
            avgProcessingTimeMs: $stats->avgProcessingTimeMs,
        );
    }

    /**
     * Get event distribution for the last 24 hours.
     *
     * @return array<string, int>
     */
    public function getEventDistribution(?CarbonImmutable $since = null): array
    {
        $since ??= CarbonImmutable::now()->subDay();

        return $this->stats()->eventDistribution(self::WEBHOOK_NAME, $since);
    }

    /**
     * Get failed webhooks count by error reason.
     *
     * @return array<string, int>
     */
    public function getFailureBreakdown(?CarbonImmutable $since = null): array
    {
        $since ??= CarbonImmutable::now()->subDay();

        return $this->stats()->failureBreakdown(self::WEBHOOK_NAME, $since);
    }

    /**
     * Get hourly webhook volume for the last 24 hours.
     *
     * @return array<string, array{total: int, processed: int, failed: int}>
     */
    public function getHourlyVolume(?CarbonImmutable $since = null): array
    {
        $since ??= CarbonImmutable::now()->subDay();

        $webhooks = $this->webhookCalls()->listByProvider(
            provider: self::WEBHOOK_NAME,
            status: null,
            eventOrFailedOnly: true,
            since: $since,
            orderBy: 'id',
            direction: 'asc',
            limit: PHP_INT_MAX,
        );

        /** @var array<string, array{total: int, processed: int, failed: int}> $buckets */
        $buckets = [];

        foreach ($webhooks as $webhook) {
            $hour = ($webhook->createdAt ?? CarbonImmutable::parse('1970-01-01 00:00:00'))->format('Y-m-d H:00:00');

            $buckets[$hour] ??= ['total' => 0, 'processed' => 0, 'failed' => 0];
            $buckets[$hour]['total']++;

            if ($webhook->status === 'processed') {
                $buckets[$hour]['processed']++;
            } elseif ($webhook->status === 'failed') {
                $buckets[$hour]['failed']++;
            }
        }

        ksort($buckets);

        return $buckets;
    }

    /**
     * Get pending webhooks that haven't been processed.
     *
     * @return list<WebhookCallRecord>
     */
    public function getPendingWebhooks(int $limit = 100): array
    {
        return $this->webhookCalls()->listByProvider(
            provider: self::WEBHOOK_NAME,
            status: 'pending',
            eventOrFailedOnly: true,
            since: null,
            orderBy: 'created_at',
            direction: 'asc',
            limit: $limit,
        );
    }

    /**
     * Get recently failed webhooks.
     *
     * @return list<WebhookCallRecord>
     */
    public function getRecentFailures(int $limit = 50): array
    {
        return $this->webhookCalls()->listByProvider(
            provider: self::WEBHOOK_NAME,
            status: 'failed',
            eventOrFailedOnly: true,
            since: null,
            orderBy: 'created_at',
            direction: 'desc',
            limit: $limit,
        );
    }

    private function stats(): WebhookStats
    {
        return app(WebhookStats::class);
    }

    private function webhookCalls(): ReadWebhookCalls
    {
        return app(ReadWebhookCalls::class);
    }
}
