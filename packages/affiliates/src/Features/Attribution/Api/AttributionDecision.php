<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

use Carbon\CarbonImmutable;

final readonly class AttributionDecision
{
    private function __construct(
        public ?string $winner,
        public string $reason,
    ) {}

    public static function resolve(?CarbonImmutable $engineTouch, ?CarbonImmutable $networkTouch, bool $networkPresent): self
    {
        if ($engineTouch === null) {
            return new self($networkTouch === null ? null : 'network', 'engine_unattributed');
        }

        if ($networkTouch === null) {
            return new self('engine', $networkPresent ? 'network_abstained' : 'engine_alone');
        }

        return $engineTouch->greaterThanOrEqualTo($networkTouch)
            ? new self('engine', 'last_touch')
            : new self('network', 'network_last_touch');
    }
}
