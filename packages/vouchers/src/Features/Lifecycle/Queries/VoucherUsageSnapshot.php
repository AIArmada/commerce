<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Queries;

use AIArmada\Vouchers\Data\VoucherUsageData;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use Illuminate\Database\Eloquent\Model;

final class VoucherUsageSnapshot
{
    public static function fromModel(VoucherUsage $usage): VoucherUsageData
    {
        $metadata = $usage->metadata;

        $voucherCode = null;

        if ($usage->relationLoaded('voucher')) {
            $voucher = $usage->getRelation('voucher');
            $code = $voucher instanceof Model ? $voucher->getAttribute('code') : null;
            $voucherCode = is_string($code) ? $code : null;
        }

        $redeemedBy = $usage->relationLoaded('redeemedBy') ? $usage->getRelation('redeemedBy') : null;
        $redeemedBy = $redeemedBy instanceof Model ? $redeemedBy : null;

        $cartIdentifier = is_array($metadata) ? ($metadata['cart_identifier'] ?? null) : null;

        if (! is_scalar($cartIdentifier)) {
            $cartIdentifier = $usage->getAttribute('cart_identifier');
        }

        return new VoucherUsageData(
            id: $usage->id,
            voucherId: $usage->voucher_id,
            discountAmount: $usage->discount_amount,
            currency: $usage->currency,
            channel: $usage->channel,
            redeemedByType: $usage->redeemed_by_type,
            redeemedById: $usage->redeemed_by_id === null ? null : (string) $usage->redeemed_by_id,
            usedAt: $usage->used_at,
            metadata: $metadata,
            notes: $usage->notes,
            voucherCode: $voucherCode,
            userIdentifier: $usage->user_identifier,
            cartIdentifier: is_scalar($cartIdentifier) ? (string) $cartIdentifier : null,
            isOrderRedemption: $usage->isOrderRedemption(),
            hasRedeemedBy: $redeemedBy !== null,
            redeemedByName: self::loadedString($redeemedBy, 'name'),
            redeemedByEmail: self::loadedString($redeemedBy, 'email'),
            redeemedByOrderNumber: self::loadedString($redeemedBy, 'order_number'),
        );
    }

    private static function loadedString(?Model $model, string $attribute): ?string
    {
        if ($model === null) {
            return null;
        }

        $value = $model->getAttribute($attribute);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
