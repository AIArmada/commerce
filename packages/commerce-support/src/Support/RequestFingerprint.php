<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Support;

use Illuminate\Http\Request;
use Stringable;

final class RequestFingerprint
{
    public static function resolve(Request $request): string
    {
        $userId = $request->user()?->getAuthIdentifier();

        if ((is_string($userId) || is_int($userId) || $userId instanceof Stringable) && (string) $userId !== '') {
            return 'user:' . $userId;
        }

        $ipAddress = (string) ($request->ip() ?? 'unknown-ip');
        $userAgent = mb_trim((string) ($request->userAgent() ?? 'unknown-agent'));

        return 'guest:' . hash('sha256', "{$ipAddress}|{$userAgent}");
    }
}
