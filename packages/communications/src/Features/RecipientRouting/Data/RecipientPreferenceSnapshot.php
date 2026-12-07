<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\RecipientRouting\Data;

use Carbon\CarbonImmutable;

final readonly class RecipientPreferenceSnapshot
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public RecipientPreferenceKey $key,
        public ?string $timezone,
        public ?string $quietHoursStart,
        public ?string $quietHoursEnd,
        public ?string $quietHoursTimezone,
        public ?CarbonImmutable $enabledAt,
        public ?CarbonImmutable $disabledAt,
        public ?CarbonImmutable $optedInAt,
        public ?CarbonImmutable $optedOutAt,
        public array $metadata,
    ) {}
}
