<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Api;

use Closure;

interface ValidateWebhookSignature
{
    /**
     * @param  (Closure(string, string): string)|null  $computeSignature
     */
    public function isValid(
        ?string $signature,
        string $signingSecret,
        string $payload,
        ?string $timestamp,
        bool $enforceTimestamp,
        int $timestampToleranceSeconds,
        string $hashAlgorithm,
        ?Closure $computeSignature = null,
    ): bool;
}
