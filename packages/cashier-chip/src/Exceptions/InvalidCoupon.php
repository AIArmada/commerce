<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Exceptions;

use AIArmada\CommerceSupport\Support\MoneyFormatter;

class InvalidCoupon extends CashierChipException
{
    public static function notFound(string $couponId): self
    {
        return new self("The coupon [{$couponId}] does not exist.");
    }

    public static function inactive(string $couponId): self
    {
        return new self("The coupon [{$couponId}] is not active or has expired.");
    }

    public static function expired(string $couponId): self
    {
        return new self("The coupon [{$couponId}] has expired.");
    }

    public static function cannotUseForeverAmountOffInCheckout(string $couponId): self
    {
        return new self(
            "The coupon [{$couponId}] is a forever amount_off coupon and cannot be used in checkout sessions. " .
            'Please use a different coupon or apply it directly to the subscription.'
        );
    }

    public static function cannotApplyForeverAmountOffToSubscription(string $couponId): self
    {
        return new self(
            "The coupon [{$couponId}] is a forever amount_off coupon and cannot be applied to subscriptions. " .
            'Please use a percentage coupon or a fixed duration amount_off coupon.'
        );
    }

    public static function foreverAmountOffCouponNotAllowed(string $couponId): self
    {
        return new self(
            "The coupon [{$couponId}] is a forever amount_off coupon which is not allowed for this operation."
        );
    }

    public static function usageLimitReached(string $couponId): self
    {
        return new self("The coupon [{$couponId}] has reached its maximum usage limit.");
    }

    public static function perUserLimitReached(string $couponId): self
    {
        return new self("You have already used the coupon [{$couponId}] the maximum number of times allowed.");
    }

    public static function minimumNotMet(string $couponId, int $minValue, string $currency): self
    {
        $currencyCode = mb_strtoupper($currency);
        $formatted = MoneyFormatter::decimalFromMinor($minValue, $currency);

        return new self(
            "The coupon [{$couponId}] requires a minimum order value of {$currencyCode} {$formatted}."
        );
    }
}
