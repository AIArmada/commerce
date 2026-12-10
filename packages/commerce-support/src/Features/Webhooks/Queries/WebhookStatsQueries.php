<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Queries;

use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookStats;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookStatsSnapshot;
use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final readonly class WebhookStatsQueries implements WebhookStats
{
    public function __construct(private WebhookOwnerResolver $owners) {}

    public function health(string $provider, DateTimeImmutable $since, ?WebhookOwnerTuple $owner = null): WebhookStatsSnapshot
    {
        $this->assertProvider($provider);

        $record = new WebhookRecord;
        $base = $this->baseQuery($provider, $owner, $since);

        $stats = Schema::hasColumn($record->getTable(), 'processing_time_ms')
            ? $base->selectRaw("COUNT(*) as total_count, SUM(CASE WHEN status = 'processed' THEN 1 ELSE 0 END) as processed_count, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_count, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count, AVG(processing_time_ms) as avg_processing_time_ms")->first()
            : $base->selectRaw("COUNT(*) as total_count, SUM(CASE WHEN status = 'processed' THEN 1 ELSE 0 END) as processed_count, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed_count, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count, 0 as avg_processing_time_ms")->first();

        return new WebhookStatsSnapshot(
            total: (int) ($stats?->getAttribute('total_count') ?? 0),
            processed: (int) ($stats?->getAttribute('processed_count') ?? 0),
            failed: (int) ($stats?->getAttribute('failed_count') ?? 0),
            pending: (int) ($stats?->getAttribute('pending_count') ?? 0),
            avgProcessingTimeMs: (float) ($stats?->getAttribute('avg_processing_time_ms') ?? 0),
        );
    }

    /** @return array<string, int> */
    public function eventDistribution(string $provider, DateTimeImmutable $since, ?WebhookOwnerTuple $owner = null): array
    {
        $this->assertProvider($provider);

        return $this->baseQuery($provider, $owner, $since)
            ->whereNotNull('event_type')
            ->selectRaw('event_type, COUNT(*) as count')
            ->groupBy('event_type')
            ->pluck('count', 'event_type')
            ->map(fn (mixed $count): int => (int) $count)
            ->toArray();
    }

    /** @return array<string, int> */
    public function failureBreakdown(string $provider, DateTimeImmutable $since, ?WebhookOwnerTuple $owner = null): array
    {
        $this->assertProvider($provider);

        $record = new WebhookRecord;

        if (! Schema::hasColumn($record->getTable(), 'last_error')) {
            return [];
        }

        return $this->baseQuery($provider, $owner, $since)
            ->where('status', 'failed')
            ->selectRaw("COALESCE(last_error, 'Unknown') as error, COUNT(*) as count")
            ->groupBy('error')
            ->pluck('count', 'error')
            ->map(fn (mixed $count): int => (int) $count)
            ->toArray();
    }

    /** @return Builder<WebhookRecord> */
    private function baseQuery(string $provider, ?WebhookOwnerTuple $owner, DateTimeImmutable $since): Builder
    {
        $query = WebhookRecord::query()
            ->where('name', $provider)
            ->where('created_at', '>=', $since)
            ->where(fn (Builder $inner): Builder => $inner->whereNotNull('event_type')->orWhere('status', 'failed'));

        return $this->owners->resolve($provider, $owner)->applyTo($query);
    }

    private function assertProvider(string $provider): void
    {
        if ($provider === '') {
            throw new InvalidArgumentException('A provider name is required to read webhook statistics.');
        }
    }
}
