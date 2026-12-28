<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support;

use RuntimeException;

final class IpHasher
{
    public static function fingerprint(?string $ip, ?string $userAgent): string
    {
        return hash_hmac('sha256', $userAgent . '|' . $ip, self::key());
    }

    public static function hash(?string $ip): ?string
    {
        if (! is_string($ip) || $ip === '') {
            return null;
        }

        return hash_hmac('sha256', 'affiliates-ip-v1|' . $ip, self::key());
    }

    private static function key(): string
    {
        $key = config('affiliates.security.ip_hash_key') ?? config('app.key');

        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Affiliate IP hashing requires a configured secret key.');
        }

        return $key;
    }
}
