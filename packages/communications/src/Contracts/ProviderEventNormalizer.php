<?php

declare(strict_types=1);

namespace AIArmada\Communications\Contracts;

use AIArmada\Communications\Data\ProviderEventData;

interface ProviderEventNormalizer
{
    /** @param array<string, mixed> $payload */
    public function normalize(string $provider, array $payload): ProviderEventData;

    public function supports(string $provider): bool;
}
