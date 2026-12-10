<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Queries;

use AIArmada\Chip\Data\WebhookHealth;
use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookStats;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;

class WebhookMonitor
{
    private const WEBHOOK_NAME = 'chip.webhook';

    public function getHealth(?CarbonImmutable $since = null): WebhookHealth
    {
        $since ??= CarbonImmutable::now()->subDay();
        [$ownerType, $ownerId, $includeGlobal] = $this->ownerSelection();

        $stats = $this->stats()->health(self::WEBHOOK_NAME, 'chip.owner', $ownerType, $ownerId, $includeGlobal, $since);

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
        [$ownerType, $ownerId, $includeGlobal] = $this->ownerSelection();

        return $this->stats()->eventDistribution(self::WEBHOOK_NAME, 'chip.owner', $ownerType, $ownerId, $includeGlobal, $since);
    }

    /**
     * Get failed webhooks count by error reason.
     *
     * @return array<string, int>
     */
    public function getFailureBreakdown(?CarbonImmutable $since = null): array
    {
        $since ??= CarbonImmutable::now()->subDay();
        [$ownerType, $ownerId, $includeGlobal] = $this->ownerSelection();

        return $this->stats()->failureBreakdown(self::WEBHOOK_NAME, 'chip.owner', $ownerType, $ownerId, $includeGlobal, $since);
    }

    /**
     * Get hourly webhook volume for the last 24 hours.
     *
     * @return array<string, array{total: int, processed: int, failed: int}>
     */
    public function getHourlyVolume(?CarbonImmutable $since = null): array
    {
        $since ??= CarbonImmutable::now()->subDay();
        [$ownerType, $ownerId, $includeGlobal] = $this->ownerSelection();

        $webhooks = $this->webhookCalls()->listByProvider(
            provider: self::WEBHOOK_NAME,
            ownerConfigKey: 'chip.owner',
            ownerType: $ownerType,
            ownerId: $ownerId,
            includeGlobal: $includeGlobal,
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
        [$ownerType, $ownerId, $includeGlobal] = $this->ownerSelection();

        return $this->webhookCalls()->listByProvider(
            provider: self::WEBHOOK_NAME,
            ownerConfigKey: 'chip.owner',
            ownerType: $ownerType,
            ownerId: $ownerId,
            includeGlobal: $includeGlobal,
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
        [$ownerType, $ownerId, $includeGlobal] = $this->ownerSelection();

        return $this->webhookCalls()->listByProvider(
            provider: self::WEBHOOK_NAME,
            ownerConfigKey: 'chip.owner',
            ownerType: $ownerType,
            ownerId: $ownerId,
            includeGlobal: $includeGlobal,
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

    /** @return array{0: string|null, 1: string|null, 2: bool} */
    private function ownerSelection(): array
    {
        $scope = OwnerScopeConfigFactory::fromConfig('chip.owner');

        if (! $scope->enabled) {
            return [null, null, false];
        }

        $owner = OwnerContext::resolveConfigured($scope);

        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return [$owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey(), $scope->includeGlobal];
    }
}
