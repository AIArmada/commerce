<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Actions;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ValidateWebhookSignature;
use Closure;

final readonly class HmacWebhookSignatureValidator implements ValidateWebhookSignature
{
    /** @param (Closure(string, string): string)|null $computeSignature */
    public function isValid(
        ?string $signature,
        string $signingSecret,
        string $payload,
        ?string $timestamp,
        bool $enforceTimestamp,
        int $timestampToleranceSeconds,
        string $hashAlgorithm,
        ?Closure $computeSignature = null,
    ): bool {
        if (empty($signature)) {
            return false;
        }

        if (empty($signingSecret)) {
            return false;
        }

        if ($enforceTimestamp && ! $this->isTimestampFresh($timestamp, $timestampToleranceSeconds)) {
            return false;
        }

        $expectedSignature = $computeSignature !== null
            ? $computeSignature($payload, $signingSecret)
            : hash_hmac($hashAlgorithm, $payload, $signingSecret);

        return hash_equals($expectedSignature, self::stripSchemePrefix($signature, $hashAlgorithm));
    }

    private function isTimestampFresh(?string $timestamp, int $toleranceSeconds): bool
    {
        if ($timestamp === null || ! is_numeric($timestamp)) {
            return false;
        }

        $value = (int) $timestamp;
        $now = time();

        return $value >= $now - $toleranceSeconds && $value <= $now + $toleranceSeconds;
    }

    private static function stripSchemePrefix(string $signature, string $hashAlgorithm): string
    {
        $prefix = mb_strtolower($hashAlgorithm) . '=';

        if (str_starts_with(mb_strtolower($signature), $prefix)) {
            $stripped = mb_substr($signature, mb_strlen($prefix));

            if ($stripped !== '') {
                return $stripped;
            }
        }

        return $signature;
    }
}
