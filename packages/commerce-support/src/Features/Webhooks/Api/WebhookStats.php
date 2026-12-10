<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use DateTimeImmutable;

interface WebhookStats
{
    public function health(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, bool $includeGlobal, DateTimeImmutable $since): WebhookStatsSnapshot;

    /** @return array<string, int> */
    public function eventDistribution(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, bool $includeGlobal, DateTimeImmutable $since): array;

    /** @return array<string, int> */
    public function failureBreakdown(string $provider, string $ownerConfigKey, ?string $ownerType, ?string $ownerId, bool $includeGlobal, DateTimeImmutable $since): array;
}
