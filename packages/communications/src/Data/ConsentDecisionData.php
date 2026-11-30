<?php

declare(strict_types=1);

namespace AIArmada\Communications\Data;

final readonly class ConsentDecisionData
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public bool $consented,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
