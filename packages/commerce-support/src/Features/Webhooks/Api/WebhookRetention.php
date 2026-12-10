<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use DateTimeImmutable;

interface WebhookRetention
{
    public function count(string $provider, ?WebhookOwnerTuple $owner, DateTimeImmutable $cutoff, string $status): int;

    public function delete(string $provider, ?WebhookOwnerTuple $owner, DateTimeImmutable $cutoff, string $status): int;
}
