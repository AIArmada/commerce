<?php

declare(strict_types=1);

namespace AIArmada\Chip\Webhooks;

use Illuminate\Http\Request;

/**
 * Decode the exact signed bytes once per request. Do not use the mutable
 * input bag to select a brand key or identify the authenticated owner.
 */
final class ChipWebhookPayload
{
    /** @return array<string, mixed> */
    public static function read(Request $request): array
    {
        $body = (string) $request->getContent();
        $cached = $request->attributes->get(self::class);

        if (is_array($cached) && ($cached['body'] ?? null) === $body && is_array($cached['payload'] ?? null)) {
            return $cached['payload'];
        }

        $decoded = json_decode($body, true);
        $payload = is_array($decoded) ? $decoded : [];
        $request->attributes->set(self::class, ['body' => $body, 'payload' => $payload]);

        return $payload;
    }
}
