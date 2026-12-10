<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use DateTimeImmutable;

interface ReadWebhookCalls
{
    public function modelClass(): string;

    public function find(string $provider, int $id, ?WebhookOwnerTuple $owner = null): ?WebhookCallRecord;

    /** @return list<WebhookCallRecord> */
    public function listByProvider(string $provider, ?string $status, bool $eventOrFailedOnly, ?DateTimeImmutable $since, string $orderBy, string $direction, int $limit, ?WebhookOwnerTuple $owner = null): array;

    /**
     * @param  array<int, int>  $schedule
     * @return list<WebhookCallRecord>
     */
    public function listRetryable(string $provider, array $schedule, int $staleMinutes, int $limit, ?WebhookOwnerTuple $owner = null): array;

    /** @return list<WebhookOwnerTuple> */
    public function distinctOwnerTuples(string $provider): array;
}
