<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Actions;

use AIArmada\Checkout\Data\DiscountCommitment;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\States\Completed;
use AIArmada\Vouchers\Runtime\VoucherServiceInterface;
use InvalidArgumentException;

/**
 * Redeems voucher commitments only after checkout has created its order.
 *
 * Discount evaluation happens before order creation, so consuming a voucher
 * from a discount provider's commit method would either attach usage to the
 * checkout-session id or consume it before the payment can succeed.
 */
final readonly class RedeemCheckoutVouchers
{
    public function handle(CheckoutSession $session): void
    {
        if (! $session->status->is(Completed::class)) {
            return;
        }

        $commitments = array_filter(
            $this->commitments($session->discount_data ?? []),
            static fn (DiscountCommitment $commitment): bool => $commitment->providerKey === 'vouchers',
        );

        if ($commitments === []) {
            return;
        }

        $orderId = $session->order_id;

        if (! is_string($orderId) || $orderId === '') {
            throw new InvalidArgumentException('Voucher redemption requires an order.');
        }

        $voucherService = app(VoucherServiceInterface::class);

        foreach ($commitments as $commitment) {
            $voucherId = $commitment->meta['voucher_id'] ?? null;

            if ($commitment->reservationToken === '' || ! is_string($voucherId) || $voucherId === '') {
                throw new InvalidArgumentException('Voucher commitments require an exact voucher identity.');
            }

            $currency = is_string($session->currency) && $session->currency !== ''
                ? $session->currency
                : null;

            // Redemption is idempotent for the voucher and order. Keep the
            // reservation until redemption succeeds so a retry cannot lose it.
            $voucherService->redeem(
                code: $commitment->reservationToken,
                orderId: $orderId,
                discountAmount: $commitment->appliedAmount,
                currency: $currency,
                voucherId: $voucherId,
            );
            $voucherService->release($commitment->reservationToken, (string) $session->getKey(), $voucherId);
        }
    }

    /**
     * @param  array<string, mixed>  $discountData
     * @return array<int, DiscountCommitment>
     */
    private function commitments(array $discountData): array
    {
        $rawCommitments = $discountData['commitments'] ?? [];

        if (! is_array($rawCommitments)) {
            return [];
        }

        $commitments = [];

        foreach ($rawCommitments as $rawCommitment) {
            if (is_array($rawCommitment)) {
                $commitments[] = DiscountCommitment::fromArray($rawCommitment);
            }
        }

        return $commitments;
    }
}
