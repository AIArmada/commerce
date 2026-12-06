<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Data;

use Carbon\CarbonInterface;

final readonly class PushDestinationData
{
    public function __construct(
        public string $token,
        public ?string $platform = null,
        public ?string $appVersion = null,
        public ?string $deviceLabel = null,
        public ?string $locale = null,
        public ?string $timezone = null,
        public ?CarbonInterface $lastSeenAt = null,
    ) {}
}
