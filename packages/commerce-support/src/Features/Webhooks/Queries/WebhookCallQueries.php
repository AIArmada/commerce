<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Queries;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Spatie\WebhookClient\Models\WebhookCall;

final readonly class WebhookCallQueries implements ReadWebhookCalls
{
    use WebhookOwnerFilter;

    private const array CORE_COLUMNS = [
        'id', 'name', 'url', 'headers', 'payload', 'attachments', 'exception',
        'status', 'event_type', 'event_id', 'retry_count', 'last_retry_at',
        'processed_at', 'failed_at', 'created_at', 'updated_at',
        'owner_type', 'owner_id',
    ];

    public function modelClass(): string
    {
        return WebhookRecord::class;
    }

    public function find(string $provider, string $ownerConfigKey, int $id, ?string $ownerType, ?string $ownerId, bool $includeGlobal = false): ?WebhookCallRecord
    {
        $this->assertReadSelection($provider, $ownerConfigKey, $ownerType, $ownerId);

        if ($id <= 0) {
            throw new InvalidArgumentException('A positive webhook call id is required to read a webhook call.');
        }

        $query = WebhookRecord::query()->where('name', $provider)->whereKey($id);
        $query = $this->applyOwnerFilter($query, $ownerConfigKey, $ownerType, $ownerId, $includeGlobal);

        $record = $query->first();

        return $record === null ? null : self::recordFrom($record);
    }

    /** @return list<WebhookCallRecord> */
    public function listByProvider(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, bool $includeGlobal, ?string $status, bool $eventOrFailedOnly, ?DateTimeImmutable $since, string $orderBy, string $direction, int $limit): array
    {
        $this->assertReadSelection($provider, $ownerConfigKey, $ownerType, $ownerId);

        $direction = mb_strtolower($direction);

        if (! in_array($orderBy, ['id', 'created_at', 'updated_at'], true) || ! in_array($direction, ['asc', 'desc'], true) || $limit < 0) {
            throw new InvalidArgumentException('Invalid webhook call list selection.');
        }

        $query = WebhookRecord::query()->where('name', $provider);

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($eventOrFailedOnly) {
            $query->where(fn (Builder $inner): Builder => $inner->whereNotNull('event_type')->orWhere('status', 'failed'));
        }

        if ($since !== null) {
            $query->where('created_at', '>=', $since);
        }

        $query = $this->applyOwnerFilter($query, $ownerConfigKey, $ownerType, $ownerId, $includeGlobal);

        return array_values($query->orderBy($orderBy, $direction)->limit($limit)->get()
            ->map(fn (WebhookRecord $record): WebhookCallRecord => self::recordFrom($record))
            ->all());
    }

    /** @param array<int, int> $schedule */
    public function listRetryable(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, array $schedule, int $staleMinutes, int $limit): array
    {
        if ($provider === '' || $ownerConfigKey === '' || ($ownerType === null) !== ($ownerId === null)
            || $schedule === [] || array_keys($schedule) !== range(1, count($schedule)) || min($schedule) < 0 || $staleMinutes < 1 || $limit < 0) {
            throw new InvalidArgumentException('Invalid webhook retry selection or policy.');
        }

        $now = CarbonImmutable::now();
        $maxAttempts = count($schedule);
        $staleCutoff = $now->subMinutes($staleMinutes);

        $query = WebhookRecord::query()
            ->where('name', $provider)
            ->whereNotNull('event_type')
            ->where('event_type', '!=', '')
            ->whereNull('processed_at')
            ->where('retry_count', '<', $maxAttempts);

        $query = $this->applyOwnerFilter($query, $ownerConfigKey, $ownerType, $ownerId, false);

        $query->where(function (Builder $inner) use ($now, $maxAttempts, $schedule, $staleCutoff): void {
            $inner->where('status', 'failed')
                ->where(function (Builder $failed) use ($now, $maxAttempts, $schedule): void {
                    $failed->whereNull('last_retry_at');

                    for ($retryCount = 0; $retryCount < $maxAttempts; $retryCount++) {
                        $cutoff = $now->subSeconds(max(0, (int) $schedule[$retryCount + 1]));

                        $failed->orWhere(function (Builder $window) use ($retryCount, $cutoff): void {
                            $window->where('retry_count', $retryCount)
                                ->where('last_retry_at', '<=', $cutoff);
                        });
                    }
                });

            $inner->orWhere(function (Builder $stale) use ($staleCutoff): void {
                $stale->where('status', 'processing')
                    ->where('updated_at', '<=', $staleCutoff);
            });
        });

        return array_values($query->orderBy('id')->limit($limit)->get()
            ->map(fn (WebhookRecord $record): WebhookCallRecord => self::recordFrom($record))
            ->all());
    }

    /** @return list<WebhookOwnerTuple> */
    public function distinctOwnerTuples(string $provider): array
    {
        if ($provider === '') {
            throw new InvalidArgumentException('A provider name is required to read webhook owners.');
        }

        return array_values(WebhookRecord::query()
            ->where('name', $provider)
            ->select(['owner_type', 'owner_id'])
            ->distinct()
            ->orderBy('owner_type')
            ->orderBy('owner_id')
            ->get()
            ->map(fn (WebhookRecord $record): WebhookOwnerTuple => new WebhookOwnerTuple(
                $record->getAttribute('owner_type') === null ? null : (string) $record->getAttribute('owner_type'),
                $record->getAttribute('owner_id') === null ? null : (string) $record->getAttribute('owner_id'),
            ))
            ->all());
    }

    public static function recordFrom(WebhookCall $record): WebhookCallRecord
    {
        $extension = [];

        foreach (array_diff(array_keys($record->getAttributes()), self::CORE_COLUMNS) as $key) {
            $extension[$key] = $record->getAttribute($key);
        }

        return new WebhookCallRecord(
            id: (int) $record->getAttribute('id'),
            name: (string) ($record->getAttribute('name') ?? ''),
            url: $record->getAttribute('url') === null ? null : (string) $record->getAttribute('url'),
            headers: self::arrayOrNull($record->getAttribute('headers')),
            payload: self::arrayOrNull($record->getAttribute('payload')),
            attachments: self::arrayOrNull($record->getAttribute('attachments')),
            exception: self::arrayOrNull($record->getAttribute('exception')),
            status: $record->getAttribute('status') === null ? null : (string) $record->getAttribute('status'),
            eventType: $record->getAttribute('event_type') === null ? null : (string) $record->getAttribute('event_type'),
            eventId: $record->getAttribute('event_id') === null ? null : (string) $record->getAttribute('event_id'),
            retryCount: (int) ($record->getAttribute('retry_count') ?? 0),
            lastRetryAt: self::dateOrNull($record->getAttribute('last_retry_at')),
            processedAt: self::dateOrNull($record->getAttribute('processed_at')),
            failedAt: self::dateOrNull($record->getAttribute('failed_at')),
            createdAt: self::dateOrNull($record->getAttribute('created_at')),
            updatedAt: self::dateOrNull($record->getAttribute('updated_at')),
            ownerType: $record->getAttribute('owner_type') === null ? null : (string) $record->getAttribute('owner_type'),
            ownerId: $record->getAttribute('owner_id') === null ? null : (string) $record->getAttribute('owner_id'),
            attributes: $extension,
        );
    }

    /** @return array<string, mixed>|null */
    private static function arrayOrNull(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    private static function dateOrNull(mixed $value): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }
}
