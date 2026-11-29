<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Platform;

final class LedgerSourceRef
{
    public const string COUPON_PREFIX = 'coupon:';

    public static function forLeg(?string $linkId, ?string $couponCode, string $offerId): string
    {
        if ($linkId !== null && $linkId !== '') {
            return $linkId;
        }

        return self::COUPON_PREFIX . ($couponCode !== null && $couponCode !== '' ? mb_strtoupper(mb_trim($couponCode)) : $offerId);
    }

    /** @return array{link_id: string|null, coupon_code: string|null} */
    public static function parse(string $sourceRef): array
    {
        if (str_starts_with($sourceRef, self::COUPON_PREFIX)) {
            $coupon = mb_trim(mb_substr($sourceRef, mb_strlen(self::COUPON_PREFIX)));

            return ['link_id' => null, 'coupon_code' => $coupon !== '' ? mb_strtoupper($coupon) : null];
        }

        return ['link_id' => $sourceRef !== '' ? $sourceRef : null, 'coupon_code' => null];
    }
}
