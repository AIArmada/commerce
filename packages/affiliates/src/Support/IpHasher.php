<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Support;

final class IpHasher
{
    public static function hash(?string $ip): ?string
    {
        if (! is_string($ip) || $ip === '') {
            return null;
        }

        return hash('sha256', 'affiliates-ip-v1|' . $ip);
    }
}
