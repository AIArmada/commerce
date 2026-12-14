<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Api;

interface ConversionEvidenceClaimNotifications
{
    /** @return list<ConversionEvidenceClaimNotificationRecord> */
    public function pending(string $scopeReference, int $limit = 50): array;

    public function acknowledge(string $scopeReference, string $eventId): void;

    public function deliverPending(string $scopeReference, int $limit = 50): int;
}
