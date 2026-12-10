<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

final readonly class WebhookStatsSnapshot
{
    public function __construct(
        public int $total,
        public int $processed,
        public int $failed,
        public int $pending,
        public float $avgProcessingTimeMs,
    ) {}
}
