<?php

declare(strict_types=1);

namespace AIArmada\Chip\Data;

final readonly class WebhookHealth
{
    public function __construct(
        public int $total,
        public int $processed,
        public int $failed,
        public int $pending,
        public float $successRate,
        public float $avgProcessingTimeMs,
        public bool $isHealthy,
    ) {}

    public static function fromStats(
        int $total,
        int $processed,
        int $failed,
        int $pending,
        float $avgProcessingTimeMs = 0,
    ): self {
        $successRate = $total > 0
            ? round($processed / $total * 100, 2)
            : 100.0;

        $isHealthy = $successRate >= 95 && $pending < 100;

        return new self(
            total: $total,
            processed: $processed,
            failed: $failed,
            pending: $pending,
            successRate: $successRate,
            avgProcessingTimeMs: $avgProcessingTimeMs,
            isHealthy: $isHealthy,
        );
    }

    public function failureRate(): float
    {
        return $this->total > 0
            ? round($this->failed / $this->total * 100, 2)
            : 0.0;
    }
}
