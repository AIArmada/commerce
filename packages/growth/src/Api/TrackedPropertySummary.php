<?php

declare(strict_types=1);

namespace AIArmada\Growth\Api;

final readonly class TrackedPropertySummary
{
    public function __construct(
        public string $id,
        public string $name,
        public string $currency,
    ) {}
}
