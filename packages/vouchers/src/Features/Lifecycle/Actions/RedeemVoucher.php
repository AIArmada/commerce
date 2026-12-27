<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Lifecycle\Actions;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\Orders\Models\Order;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Exceptions\ManualRedemptionNotAllowedException;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherRedemption;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherUsageRecorder;
use AIArmada\Vouchers\Features\Lifecycle\Concerns\QueriesVouchers;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher as VoucherModel;
use AIArmada\Vouchers\Features\Lifecycle\Queries\VoucherSnapshot;
use AIArmada\Vouchers\Features\Lifecycle\Support\OrdersTableAvailability;
use AIArmada\Vouchers\Services\VoucherDiscountCalculator;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final class RedeemVoucher implements VoucherRedemption
{
    use QueriesVouchers;

    public function __construct(
        private readonly VoucherUsageRecorder $recorder,
        private readonly OrdersTableAvailability $ordersTable,
    ) {}

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function redeemManually(
        string $code,
        Money $discountAmount,
        ?string $reference = null,
        ?array $metadata = null,
        ?RecordReference $redeemedBy = null,
        ?string $notes = null
    ): void {
        $voucher = $this->voucherQuery()
            ->where('code', $this->normalizeCode($code))
            ->firstOrFail();

        /** @var VoucherModel $voucher */
        if (
            config('vouchers.redemption.manual_requires_flag', true)
            && ! $voucher->allowsManualRedemption()
        ) {
            throw ManualRedemptionNotAllowedException::forVoucher($voucher->code);
        }

        /** @var string $channel */
        $channel = config('vouchers.redemption.manual_channel', 'manual');

        $this->recorder->handle(
            code: $code,
            discountAmount: $discountAmount,
            channel: $channel,
            metadata: array_merge($metadata ?? [], ['reference' => $reference]),
            redeemedBy: $redeemedBy,
            notes: $notes,
            voucherId: $voucher->id
        );
    }

    /**
     * Redeem a voucher after successful order completion.
     */
    public function redeem(
        string $code,
        string $orderId,
        ?int $discountAmount = null,
        ?string $currency = null,
        ?string $voucherId = null,
    ): void {
        $voucher = $this->voucherIdentityQuery($code, $voucherId)->firstOrFail();

        /** @var VoucherModel $voucher */
        $currency = $this->resolveMoneyCurrency($currency, $voucher);

        $rawVoucherType = $voucher->getAttribute('type');
        $voucherType = $rawVoucherType instanceof VoucherType
            ? $rawVoucherType
            : VoucherType::tryFrom((string) $rawVoucherType);

        $order = $this->resolveOrder($orderId, $voucher);
        $redeemedBy = $order !== null && $order->customer_type !== null && $order->customer_id !== null
            ? new RecordReference((string) $order->customer_type, (string) $order->customer_id)
            : null;

        $discount = $discountAmount ?? $this->fallbackRedeemDiscount($voucher, $voucherType, $order);
        if ($discount < 0) {
            throw ValidationException::withMessages(['discount_amount' => 'Voucher discount cannot be negative.']);
        }

        $money = Money::{$currency}($discount);
        $metadata = [
            'order_id' => $orderId,
        ];

        if ($order instanceof Order) {
            $orderNumber = $order->getAttribute('order_number');

            if (is_string($orderNumber) && mb_trim($orderNumber) !== '') {
                $metadata['order_number'] = mb_trim($orderNumber);
            }

            foreach (['subtotal', 'discount_total', 'grand_total'] as $attribute) {
                $value = $order->getAttribute($attribute);

                if (is_numeric($value)) {
                    $metadata[$attribute] = (int) $value;
                }
            }
        }

        $this->recorder->handle(
            code: $voucher->code,
            discountAmount: $money,
            channel: 'checkout',
            metadata: $metadata,
            redeemedBy: $redeemedBy,
            voucherId: $voucher->id
        );
    }

    private function resolveMoneyCurrency(?string $currency, VoucherModel $voucher): string
    {
        $normalized = mb_strtoupper(mb_trim($currency ?? $voucher->currency));

        if (! preg_match('/^[A-Z]{3}$/', $normalized) || ! array_key_exists($normalized, Currency::getCurrencies())) {
            throw ValidationException::withMessages(['currency' => 'The redemption currency must be a supported 3-letter code.']);
        }

        return $normalized;
    }

    private function fallbackRedeemDiscount(VoucherModel $voucher, ?VoucherType $voucherType, ?Order $order): int
    {
        if ($order instanceof Order) {
            $allocated = $this->allocatedDiscountFor($order, $voucher);

            if ($allocated !== null) {
                return $allocated;
            }

            $discountTotal = $order->getAttribute('discount_total');

            if (is_numeric($discountTotal) && (int) $discountTotal > 0
                && ($voucherType === VoucherType::Percentage || $voucherType?->isCompound() === true)) {
                return (int) $discountTotal;
            }
        }

        return match ($voucherType) {
            VoucherType::Percentage => $this->percentageRedeemDiscount($voucher, $order),
            VoucherType::Fixed => (int) ($voucher->value ?? 0),
            default => 0,
        };
    }

    private function allocatedDiscountFor(Order $order, VoucherModel $voucher): ?int
    {
        $metadata = $order->getAttribute('metadata');
        $allocations = data_get(is_array($metadata) ? $metadata : [], 'discount_data.allocations', []);

        if (! is_array($allocations)) {
            return null;
        }

        $voucherId = (string) $voucher->getKey();
        $voucherCode = (string) $voucher->code;

        foreach ($allocations as $allocation) {
            if (! is_array($allocation) || ($allocation['provider_key'] ?? null) !== 'vouchers') {
                continue;
            }

            $meta = is_array($allocation['meta'] ?? null) ? $allocation['meta'] : [];
            $allocationVoucherId = is_string($meta['voucher_id'] ?? null) ? $meta['voucher_id'] : null;
            $allocationCode = is_string($allocation['code'] ?? null) ? $allocation['code'] : null;
            $matchesVoucher = $allocationVoucherId !== null
                ? $allocationVoucherId === $voucherId
                : $allocationCode === $voucherCode;

            if (! $matchesVoucher) {
                continue;
            }

            $amount = $allocation['requested_amount'] ?? null;

            if (is_numeric($amount) && (int) $amount >= 0) {
                return (int) $amount;
            }
        }

        return null;
    }

    /**
     * Recompute a percentage discount from the order subtotal when the
     * caller did not supply the allocated checkout amount, so the usage
     * row records the real discount instead of zero.
     */
    private function percentageRedeemDiscount(VoucherModel $voucher, ?Order $order): int
    {
        $subtotal = $order?->getAttribute('subtotal');

        if (! is_numeric($subtotal) || (int) $subtotal <= 0) {
            return 0;
        }

        return app(VoucherDiscountCalculator::class)->calculate(VoucherSnapshot::fromModel($voucher), (int) $subtotal);
    }

    private function resolveOrder(string $orderId, VoucherModel $voucher): ?Order
    {
        if (! \class_exists(Order::class) || ! $this->ordersTable->check()) {
            return null;
        }

        $order = Order::query()
            ->withoutOwnerScope()
            ->select(['id', 'order_number', 'subtotal', 'discount_total', 'grand_total', 'customer_type', 'customer_id', 'owner_type', 'owner_id'])
            ->find($orderId);

        if (! $order instanceof Order) {
            return null;
        }

        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            if (OwnerScopeConfigFactory::fromConfig('orders.owner')->enabled && ! Order::query()->whereKey($order->getKey())->exists()) {
                throw new AuthorizationException('The order is not visible in the current owner scope.');
            }

            return $order;
        }

        $currentOwner = OwnerContext::resolve();
        $expectedOwnerType = $voucher->owner_type ?? $currentOwner?->getMorphClass();
        $expectedOwnerId = $voucher->owner_type !== null ? $voucher->owner_id : $currentOwner?->getKey();

        $orderMatchesOwner = $expectedOwnerType === null
            ? $order->owner_type === null && $order->owner_id === null
            : (string) $order->owner_type === (string) $expectedOwnerType
                && (string) $order->owner_id === (string) $expectedOwnerId;

        if (! $orderMatchesOwner) {
            throw new AuthorizationException('The order does not belong to the voucher owner.');
        }

        return $order;
    }
}
