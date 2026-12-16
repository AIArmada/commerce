<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Api;

final readonly class CommissionLineCalculationResult
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<string>  $appliedRules
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public array $lines,
        public int $promotionTotalMinor,
        public int $finalTotalMinor,
        public array $appliedRules,
        public array $metadata,
    ) {}
}
