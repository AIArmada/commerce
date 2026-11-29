<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers;

use AIArmada\Cart\Cart;
use AIArmada\Cart\Conditions\ConditionTarget;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Checkout\Data\DiscountCommitment;
use AIArmada\Checkout\Data\DiscountProposal;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Runtime\DiscountProvider;
use AIArmada\Checkout\Support\CheckoutCartResolver;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherValidationResult;
use AIArmada\Vouchers\Events\VoucherApplied;
use AIArmada\Vouchers\Runtime\VoucherServiceInterface;
use AIArmada\Vouchers\Services\VoucherDiscountCalculator;
use AIArmada\Vouchers\Stacking\Contracts\StackingPolicyInterface;
use AIArmada\Vouchers\Stacking\StackingContext;
use AIArmada\Vouchers\Support\VoucherDiscountBase;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Throwable;

final class VouchersAdapter implements DiscountProvider
{
    public function __construct(
        private readonly ?CheckoutCartResolver $cartResolver = null,
        private readonly ?DiscountCodeResolver $discountCodeResolver = null,
    ) {}

    /**
     * Apply vouchers to the checkout session.
     *
     * @param  array<string>  $codes
     * @return array{applied: array<array<string, mixed>>, discount: int}
     */
    public function applyVouchers(CheckoutSession $session, array $codes, bool $reserve = true): array
    {
        $result = $this->collectVouchers($session, $codes, $reserve);

        return ['applied' => $result['applied'], 'discount' => $result['discount']];
    }

    /**
     * @param  array<string>  $codes
     * @return array{applied: array<array<string, mixed>>, discount: int, snapshots: array<string, VoucherData>}
     */
    private function collectVouchers(CheckoutSession $session, array $codes, bool $reserve): array
    {
        if (! interface_exists(VoucherServiceInterface::class)) {
            return ['applied' => [], 'discount' => 0, 'snapshots' => []];
        }

        $voucherService = app(VoucherServiceInterface::class);
        $validationContext = $this->cartResolver()->resolveVoucherValidationContext($session);
        $liveCart = $validationContext instanceof Cart ? $validationContext : null;
        $resolvedDiscountCode = $this->discountCodeResolver()->resolve($session);
        $codes = $this->mergeUnifiedVoucherCodes($codes, $resolvedDiscountCode, $session);
        $stackingPolicy = app(StackingPolicyInterface::class);
        $acceptedConditions = collect();

        $applied = [];
        $snapshots = [];
        $seenVoucherIds = [];
        $totalDiscount = 0;
        $subtotal = max(0, (int) $session->subtotal);
        $shipping = max(0, (int) $session->shipping_total);
        $tax = max(0, (int) $session->tax_total);
        $amounts = [
            'subtotal' => $subtotal,
            'shipping' => $shipping,
            'tax' => $tax,
            'grand_total' => $subtotal + $shipping + $tax,
        ];
        $stackingContext = $liveCart instanceof Cart
            ? StackingContext::fromCart($liveCart)
            : StackingContext::fromSubtotal($subtotal);
        $allowMultiple = config('checkout.integrations.vouchers.allow_multiple', false);

        foreach ($codes as $code) {
            $voucher = $resolvedDiscountCode->isVoucher() && $resolvedDiscountCode->code === $code
                ? $resolvedDiscountCode->voucher
                : null;

            if (! is_array($voucher)) {
                $validation = $this->normalizeValidationResult(
                    $voucherService->validate($code, $validationContext),
                );

                if (! $validation['valid']) {
                    continue;
                }

                $voucher = $validation['voucher'];
            }

            if (! is_array($voucher) || isset($seenVoucherIds[$voucher['id']])) {
                continue;
            }

            $seenVoucherIds[$voucher['id']] = true;
            $code = (string) $voucher['code'];
            $voucherData = VoucherData::fromArray($voucher);
            $voucherCondition = new VoucherCondition($voucherData, 100);

            if ($stackingPolicy->canAdd($voucherCondition, $acceptedConditions, $stackingContext)->isDenied()) {
                continue;
            }

            $target = $voucherCondition->getTargetDefinition();
            $base = VoucherDiscountBase::forAmounts(
                $target,
                $amounts['subtotal'],
                $amounts['shipping'],
                $amounts['tax'],
                $amounts['grand_total'],
            );
            $discount = $this->calculateVoucherDiscount($voucher, $base, $liveCart);
            $freeShipping = $voucherData->isFreeShipping();

            if ($discount <= 0 && ! $freeShipping) {
                continue;
            }

            // Reserve the voucher
            if ($reserve) {
                $voucherService->reserve($code, $session->id, (string) $voucher['id']);
            }

            // Dispatch only for an actual cart application. Discount evaluation must stay
            // side-effect free because it can run repeatedly during checkout retries.
            if ($reserve && $liveCart !== null && class_exists(VoucherApplied::class)) {
                Event::dispatch(new VoucherApplied($liveCart, $voucherData));
            }

            $applied[] = [
                'voucher_id' => $voucher['id'],
                'code' => $code,
                'type' => $voucher['type'],
                'discount' => $discount,
                'free_shipping' => $freeShipping,
                'promotion_id' => $voucher['promotion_id'] ?? null,
            ];

            $snapshots[$voucherData->id] = $voucherData;
            $totalDiscount += $discount;
            $this->reduceAmounts($amounts, $target, $discount);
            $acceptedConditions = $acceptedConditions->push($voucherCondition);

            // Stop if multiple vouchers not allowed
            if (! $allowMultiple) {
                break;
            }
        }

        return ['applied' => $applied, 'discount' => min($totalDiscount, $subtotal), 'snapshots' => $snapshots];
    }

    /**
     * Validate a voucher code.
     *
     * @return array{valid: bool, message: string|null, voucher: array<string, mixed>|null}
     */
    public function validateVoucher(string $code, CheckoutSession $session): array
    {
        if (! interface_exists(VoucherServiceInterface::class)) {
            return ['valid' => false, 'message' => 'Vouchers not available', 'voucher' => null];
        }

        $voucherService = app(VoucherServiceInterface::class);

        return $this->normalizeValidationResult(
            $voucherService->validate($code, $this->cartResolver()->resolveVoucherValidationContext($session)),
        );
    }

    /**
     * Release a voucher reservation.
     *
     * @param  string|null  $sessionId  When provided, only releases that session's reservation
     */
    public function releaseVoucher(string $code, ?string $sessionId = null, ?string $voucherId = null): void
    {
        if (! interface_exists(VoucherServiceInterface::class)) {
            return;
        }

        $voucherService = app(VoucherServiceInterface::class);
        $voucherService->release($code, $sessionId, $voucherId);
    }

    /**
     * Redeem vouchers after successful checkout.
     *
     * @param  array<string>  $codes
     */
    public function redeemVouchers(array $codes, string $orderId): void
    {
        if (! interface_exists(VoucherServiceInterface::class)) {
            return;
        }

        $voucherService = app(VoucherServiceInterface::class);

        foreach ($codes as $code) {
            $voucherService->redeem($code, $orderId);
        }
    }

    /**
     * @param  array<string, mixed>  $voucher
     */
    private function calculateVoucherDiscount(array $voucher, int $subtotal, ?Cart $cart): int
    {
        if (! class_exists(VoucherDiscountCalculator::class)) {
            return 0;
        }

        $voucherData = VoucherData::fromArray($voucher);
        $discountCalculator = app(VoucherDiscountCalculator::class);

        return $discountCalculator->calculate($voucherData, $subtotal, $cart);
    }

    /**
     * @return array{valid: bool, message: string|null, voucher: array<string, mixed>|null}
     */
    private function normalizeValidationResult(
        VoucherValidationResult $validation,
    ): array {
        $voucher = null;

        if ($validation->isValid) {
            $snapshot = $validation->getDetail('voucher');

            if (! is_array($snapshot) || ! is_string($snapshot['id'] ?? null) || $snapshot['id'] === '') {
                return ['valid' => false, 'message' => 'Voucher not found.', 'voucher' => null];
            }

            $voucher = VoucherData::fromArray($snapshot)->toArray();
        }

        return [
            'valid' => $validation->isValid,
            'message' => $validation->reason,
            'voucher' => $voucher,
        ];
    }

    /**
     * @param  array<string>  $codes
     * @return array<string>
     */
    private function mergeUnifiedVoucherCodes(array $codes, ResolvedDiscountCode $resolvedDiscountCode, CheckoutSession $session): array
    {
        if ($resolvedDiscountCode->isVoucher() && is_string($resolvedDiscountCode->code)) {
            array_unshift($codes, $resolvedDiscountCode->code);
        }

        $conditions = $session->cart_snapshot['conditions'] ?? [];

        if (is_array($conditions)) {
            foreach ($conditions as $condition) {
                if (! is_array($condition) || ($condition['type'] ?? null) !== 'voucher') {
                    continue;
                }

                $code = data_get($condition, 'attributes.voucher_code');

                if (is_string($code) && mb_trim($code) !== '') {
                    $codes[] = mb_trim($code);
                }
            }
        }

        $normalized = array_filter(array_map(
            static fn (mixed $code): ?string => is_string($code) && mb_trim($code) !== '' ? mb_trim($code) : null,
            $codes,
        ));

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array{subtotal: int, shipping: int, tax: int, grand_total: int}  $amounts
     */
    private function reduceAmounts(array &$amounts, ConditionTarget $target, int $discount): void
    {
        if ($discount <= 0) {
            return;
        }

        $amounts['grand_total'] = max(0, $amounts['grand_total'] - $discount);

        match ($target->phase) {
            ConditionPhase::PRE_ITEM,
            ConditionPhase::ITEM_DISCOUNT,
            ConditionPhase::ITEM_POST,
            ConditionPhase::CART_SUBTOTAL,
            ConditionPhase::TAXABLE => $amounts['subtotal'] = max(0, $amounts['subtotal'] - $discount),
            ConditionPhase::SHIPPING => $amounts['shipping'] = max(0, $amounts['shipping'] - $discount),
            ConditionPhase::TAX => $amounts['tax'] = max(0, $amounts['tax'] - $discount),
            ConditionPhase::PAYMENT,
            ConditionPhase::GRAND_TOTAL,
            ConditionPhase::CUSTOM => null,
        };
    }

    private function cartResolver(): CheckoutCartResolver
    {
        return $this->cartResolver ?? app(CheckoutCartResolver::class);
    }

    private function discountCodeResolver(): DiscountCodeResolver
    {
        return $this->discountCodeResolver ?? app(DiscountCodeResolver::class);
    }

    public function providerKey(): string
    {
        return 'vouchers';
    }

    public function evaluate(CheckoutSession $session, array $discountData): array
    {
        $codes = $discountData['voucher_codes'] ?? [];
        $result = $this->collectVouchers($session, is_array($codes) ? $codes : [], reserve: false);
        $proposals = [];

        foreach ($result['applied'] as $applied) {
            $proposals[] = new DiscountProposal(
                providerKey: 'vouchers',
                candidateKey: 'voucher:' . ($applied['code'] ?? ''),
                requestedAmount: $applied['discount'] ?? 0,
                label: $applied['code'] ?? null,
                code: $applied['code'] ?? null,
                priority: 50,
                meta: [
                    'voucher_id' => $applied['voucher_id'] ?? null,
                    'free_shipping' => (bool) ($applied['free_shipping'] ?? false),
                ],
                providerContext: ['voucher' => $result['snapshots'][$applied['voucher_id']]],
            );
        }

        return $proposals;
    }

    public function commit(CheckoutSession $session, array $accepted): array
    {
        $vouchers = [];

        foreach ($accepted as $proposal) {
            $voucherId = $proposal->meta['voucher_id'] ?? null;

            if ($proposal->code === null || ! is_string($voucherId) || $voucherId === '') {
                throw new InvalidArgumentException('Voucher commitments require an exact voucher identity.');
            }

            $voucher = $proposal->providerContext['voucher'] ?? null;

            if (! $voucher instanceof VoucherData || $voucher->id !== $voucherId || $voucher->code !== $proposal->code) {
                throw new InvalidArgumentException('Voucher commitments require the validated voucher snapshot.');
            }

            $vouchers[$voucherId] = $voucher;
        }

        if ($vouchers === []) {
            return [];
        }

        $sessionId = (string) $session->getKey();
        $reservedVouchers = [];

        try {
            foreach ($vouchers as $voucherId => $voucher) {
                $this->voucherService()->reserve($voucher->code, $sessionId, (string) $voucherId);
                $reservedVouchers[$voucherId] = $voucher->code;
            }

            $this->dispatchVoucherAppliedEvents($session, $vouchers);
        } catch (Throwable $exception) {
            foreach ($reservedVouchers as $voucherId => $code) {
                $this->releaseVoucher($code, $sessionId, (string) $voucherId);
            }

            throw $exception;
        }

        $commitments = [];
        foreach ($accepted as $proposal) {
            $key = $proposal->providerKey . ':' . $proposal->candidateKey;
            $commitments[$key] = new DiscountCommitment(
                providerKey: 'vouchers',
                candidateKey: $proposal->candidateKey,
                appliedAmount: $proposal->requestedAmount,
                reservationToken: $proposal->code ?? $proposal->candidateKey,
                meta: $proposal->meta,
            );
        }

        return $commitments;
    }

    /**
     * Dispatch cart-application events after a checkout commitment is reserved.
     *
     * @param  array<string, VoucherData>  $vouchers
     */
    private function dispatchVoucherAppliedEvents(CheckoutSession $session, array $vouchers): void
    {
        if (! class_exists(VoucherApplied::class)) {
            return;
        }

        $cart = $this->cartResolver()->resolveVoucherValidationContext($session);

        if (! $cart instanceof Cart) {
            return;
        }

        foreach ($vouchers as $voucher) {
            Event::dispatch(new VoucherApplied($cart, $voucher));
        }
    }

    private function voucherService(): VoucherServiceInterface
    {
        return app(VoucherServiceInterface::class);
    }

    public function release(CheckoutSession $session, array $commitments): void
    {
        // Redemption happens from CheckoutCompleted, after an order exists.
        // Rollback therefore only clears the temporary reservation.
        $sessionId = (string) $session->getKey();

        foreach ($commitments as $commitment) {
            $code = $commitment->reservationToken;

            $voucherId = $commitment->meta['voucher_id'] ?? null;

            if ($code === '' || ! is_string($voucherId) || $voucherId === '') {
                throw new InvalidArgumentException('Voucher commitments require an exact voucher identity.');
            }

            $this->releaseVoucher($code, $sessionId, $voucherId);
        }
    }
}
