<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use DateTimeImmutable;

interface WebhookStats
{
    public function health(string $provider, DateTimeImmutable $since, ?WebhookOwnerTuple $owner = null): WebhookStatsSnapshot;

    /** @return array<string, int> */
    public function eventDistribution(string $provider, DateTimeImmutable $since, ?WebhookOwnerTuple $owner = null): array;

    /** @return array<string, int> */
    public function failureBreakdown(string $provider, DateTimeImmutable $since, ?WebhookOwnerTuple $owner = null): array;
}
