<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use DateTimeImmutable;

interface ReadWebhookCalls
{
    public function modelClass(): string;

    public function find(string $provider, string $ownerConfigKey, int $id, ?string $ownerType, ?string $ownerId, bool $includeGlobal = false): ?WebhookCallRecord;

    /** @return list<WebhookCallRecord> */
    public function listByProvider(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, bool $includeGlobal, ?string $status, bool $eventOrFailedOnly, ?DateTimeImmutable $since, string $orderBy, string $direction, int $limit): array;

    /**
     * @param  array<int, int>  $schedule
     * @return list<WebhookCallRecord>
     */
    public function listRetryable(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, array $schedule, int $staleMinutes, int $limit): array;

    /** @return list<WebhookOwnerTuple> */
    public function distinctOwnerTuples(string $provider): array;
}
