<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Cart\Cart;
use AIArmada\Checkout\Data\PromoCodeValidationResult;
use AIArmada\Checkout\Support\PromotionTargetingCart;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Targeting\TargetingContext;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Promotions\Runtime\PromotionServiceInterface;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Data\VoucherValidationResult;
use AIArmada\Vouchers\Runtime\VoucherServiceInterface;
use AIArmada\Vouchers\Services\VoucherDiscountCalculator;
use AIArmada\Vouchers\Support\VoucherDiscountBase;

final readonly class ValidatePromoCodeAction
{
    public function __construct(
        private VoucherDiscountCalculator $discountCalculator,
        private ?VoucherServiceInterface $voucherService = null,
        private ?PromotionServiceInterface $promotionService = null,
    ) {}

    /**
     * @param  array<string, mixed>|Cart  $context  Cart or array with 'subtotal' key
     */
    public function handle(string $code, array | Cart $context, string $currency = 'MYR'): PromoCodeValidationResult
    {
        $code = mb_trim($code);

        if ($code === '') {
            return PromoCodeValidationResult::invalid('Enter a promo code to apply.');
        }

        $subtotal = $this->resolveSubtotal($context);
        $voucherFailure = null;

        $voucherResult = $this->validateVoucher($code, $context, $subtotal, $currency, $voucherFailure);

        if ($voucherResult !== null) {
            return $voucherResult;
        }

        $promotionResult = $this->validatePromotion($code, $context, $subtotal, $currency);

        if ($promotionResult !== null) {
            return $promotionResult;
        }

        return PromoCodeValidationResult::invalid(
            $voucherFailure ?? 'This code is not valid. Check the spelling or try another code.'
        );
    }

    /** @param array<string, mixed>|Cart $context */
    private function validateVoucher(string $code, array | Cart $context, int $subtotal, string $currency, ?string &$voucherFailure): ?PromoCodeValidationResult
    {
        $voucherService = $this->voucherService;

        if ($voucherService === null) {
            return null;
        }

        $validation = $voucherService->validate($code, $context);

        if (! $validation->isValid) {
            if ($voucherService->find($code) !== null) {
                $voucherFailure = $validation->reason ?? 'This voucher cannot be applied to your cart.';
            }

            return null;
        }

        $voucherData = $this->resolveVoucherData($validation);

        if ($voucherData === null) {
            return null;
        }

        if (! $voucherData->isActive() || ! $voucherData->isWithinDateRange()) {
            $voucherFailure = 'This voucher is not active.';

            return null;
        }

        $discount = $this->calculateDiscount($voucherData, $subtotal, $context);

        if ($discount <= 0 && $voucherData->type !== VoucherType::FreeShipping) {
            $voucherFailure = 'This voucher cannot be applied to your cart.';

            return null;
        }

        $label = match ($voucherData->type) {
            VoucherType::Fixed => '-' . MoneyFormatter::formatMinor($discount, $voucherData->currency),
            VoucherType::Percentage => '-' . ($voucherData->value / 100) . '%',
            VoucherType::FreeShipping => 'Free Shipping',
            default => '-' . MoneyFormatter::formatMinor($discount, $voucherData->currency),
        };

        return PromoCodeValidationResult::valid(
            discount: $discount,
            type: 'voucher',
            label: $label,
            name: $voucherData->name,
        );
    }

    /** @param array<string, mixed>|Cart $context */
    private function validatePromotion(string $code, array | Cart $context, int $subtotal, string $currency): ?PromoCodeValidationResult
    {
        $promotionService = $this->promotionService;

        if ($promotionService === null) {
            return null;
        }

        $targetingContext = $context instanceof Cart
            ? TargetingContext::fromCart($context, ['currency' => $currency])
            : new TargetingContext(
                cart: PromotionTargetingCart::fromArray($context),
                metadata: ['currency' => $currency],
            );

        $promotion = $promotionService->findApplicableCodePromotion($code, $targetingContext);

        if (! $promotion instanceof Promotion) {
            return null;
        }

        $discount = $promotion->calculateDiscount($subtotal);

        if ($discount <= 0) {
            return null;
        }

        $label = match ($promotion->type->value) {
            'percentage' => '-' . $promotion->discount_value . '%',
            default => '-' . MoneyFormatter::formatMinor($discount, $currency),
        };

        return PromoCodeValidationResult::valid(
            discount: $discount,
            type: 'promotion',
            label: $label,
            name: $promotion->name,
        );
    }

    private function resolveVoucherData(VoucherValidationResult $validation): ?VoucherData
    {
        $snapshot = $validation->getDetail('voucher');

        if (! is_array($snapshot) || ! is_string($snapshot['id'] ?? null) || $snapshot['id'] === '') {
            return null;
        }

        return VoucherData::fromArray($snapshot);
    }

    /** @param array<string, mixed>|Cart $context */
    private function calculateDiscount(VoucherData $voucherData, int $subtotal, array | Cart $context): int
    {
        $calculator = $this->discountCalculator;

        if ($context instanceof Cart) {
            $subtotal = VoucherDiscountBase::forCart($context, VoucherCondition::targetFor($voucherData));
        }

        return $calculator->calculate($voucherData, $subtotal, $context instanceof Cart ? $context : null);
    }

    /** @param array<string, mixed>|Cart $context */
    private function resolveSubtotal(array | Cart $context): int
    {
        if ($context instanceof Cart) {
            return (int) $context->getRawSubtotalWithoutConditions();
        }

        return (int) ($context['subtotal'] ?? 0);
    }
}
