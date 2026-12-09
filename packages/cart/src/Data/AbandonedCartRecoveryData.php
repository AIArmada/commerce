<?php

declare(strict_types=1);

namespace AIArmada\Cart\Data;

final readonly class AbandonedCartRecoveryData
{
    public function __construct(
        public string $identifier,
        public string $instance,
        public int $total,
        public string $currency,
        public ?string $firstItemName,
        public ?string $preferredDate,
    ) {}
}
