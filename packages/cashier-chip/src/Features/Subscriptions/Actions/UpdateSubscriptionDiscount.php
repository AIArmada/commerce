<?php

declare(strict_types=1);

namespace AIArmada\CashierChip\Features\Subscriptions\Actions;

use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CashierChip\Billing\Coupon;
use AIArmada\CashierChip\Billing\VoucherIntegration;
use AIArmada\CashierChip\Exceptions\InvalidCoupon;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherCatalog;
use Akaunting\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;

final readonly class UpdateSubscriptionDiscount
{
    public function __construct(
        private ?VoucherCatalog $vouchers = null,
    ) {}

    public function applyCoupon(Subscription $subscription, string $couponId): void
    {
        $subscription->getConnection()->transaction(function () use ($subscription, $couponId): void {
            $locked = $subscription->newQuery()->forOwner(includeGlobal: false)->whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();
            $coupon = $this->validateCouponForApplication($couponId);

            if ($locked->hasUnknownPrices()) {
                throw new InvalidArgumentException('Cannot apply a coupon to a subscription with unknown item prices. Provide unit_amount for every item.');
            }

            $discount = $coupon->calculateDiscount($locked->calculateSubscriptionAmount());

            if ($discount > 0) {
                $vouchers = $this->vouchers;

                if ($vouchers === null) {
                    throw new LogicException('Subscription coupon application requires the optional aiarmada/vouchers package.');
                }

                if ($vouchers->connectionName() !== $locked->getConnection()->getName()) {
                    throw new LogicException('Subscription coupon application requires a shared database connection.');
                }

                $this->recordCouponUsage($locked, $coupon, $discount);
            }

            $locked->fill([
                'coupon_id' => $coupon->id(),
                'coupon_discount' => $discount,
                'coupon_duration' => $coupon->duration(),
                'coupon_applied_at' => CarbonImmutable::now(),
            ])->saveOrFail();
        });

        $subscription->refresh();
    }

    public function removeDiscount(Subscription $subscription): void
    {
        $subscription->getConnection()->transaction(function () use ($subscription): void {
            $locked = $subscription->newQuery()->forOwner(includeGlobal: false)->whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();

            $locked->fill([
                'coupon_id' => null,
                'coupon_discount' => null,
                'coupon_duration' => null,
                'coupon_applied_at' => null,
            ])->saveOrFail();
        });

        $subscription->refresh();
    }

    private function validateCouponForApplication(string $couponId): Coupon
    {
        $coupon = $this->retrieveCoupon($couponId);

        if (! $coupon) {
            throw InvalidCoupon::notFound($couponId);
        }

        if (! $coupon->isValid()) {
            throw InvalidCoupon::inactive($couponId);
        }

        if ($coupon->isForeverAmountOff()) {
            throw InvalidCoupon::cannotApplyForeverAmountOffToSubscription($couponId);
        }

        return $coupon;
    }

    public function retrieveCoupon(string $couponId): ?Coupon
    {
        $service = VoucherIntegration::service();

        $voucherData = $service->find($couponId);

        if (! $voucherData) {
            return null;
        }

        return new Coupon($voucherData);
    }

    private function recordCouponUsage(Subscription $subscription, Coupon $coupon, int $discountAmount): void
    {
        $service = VoucherIntegration::service();

        $subscription->loadMissing('billable');
        $billable = $subscription->getRelation('billable');

        if (! $billable instanceof Model || ! $billable instanceof BillableModel) {
            throw new LogicException('A billable model is required to record coupon usage.');
        }

        $currency = $billable->preferredCurrency();

        $service->recordUsage(
            code: $coupon->id(),
            discountAmount: Money::$currency($discountAmount),
            channel: 'subscription',
            metadata: ['subscription_id' => $subscription->id],
            redeemedBy: $billable,
            voucherId: $coupon->asVoucherData()->id,
        );
    }
}
