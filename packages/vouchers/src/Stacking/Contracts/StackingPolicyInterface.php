<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Stacking\Contracts;

use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Stacking\Enums\StackingMode;
use AIArmada\Vouchers\Stacking\StackingContext;
use AIArmada\Vouchers\Stacking\StackingDecision;
use Illuminate\Support\Collection;

interface StackingPolicyInterface
{
    /**
     * Check if a voucher can be added given existing vouchers.
     *
     * @param  VoucherCondition  $newVoucher  The voucher to add
     * @param  Collection<int, VoucherCondition>  $existingVouchers  Currently applied vouchers
     * @param  StackingContext  $context  The cart or frozen checkout amount boundary
     * @return StackingDecision Whether the voucher can be added
     */
    public function canAdd(
        VoucherCondition $newVoucher,
        Collection $existingVouchers,
        StackingContext $context
    ): StackingDecision;

    /**
     * Resolve conflicts when maximum vouchers exceeded.
     *
     * Returns the vouchers that should remain after conflict resolution.
     * This may involve removing the oldest, lowest-value, or lowest-priority vouchers.
     *
     * @param  Collection<int, VoucherCondition>  $vouchers  All vouchers including the new one
     * @param  StackingContext  $context  The cart or frozen checkout amount boundary
     * @return Collection<int, VoucherCondition> The vouchers that should remain
     */
    public function resolveConflict(
        Collection $vouchers,
        StackingContext $context
    ): Collection;

    /**
     * Calculate optimal application order for vouchers.
     *
     * For sequential stacking, the order affects the final discount.
     * Returns vouchers sorted by application order.
     *
     * @param  Collection<int, VoucherCondition>  $vouchers  Vouchers to order
     * @param  StackingContext  $context  The cart or frozen checkout amount boundary
     * @return Collection<int, VoucherCondition> Vouchers in optimal application order
     */
    public function getApplicationOrder(
        Collection $vouchers,
        StackingContext $context
    ): Collection;

    public function getMode(): StackingMode;

    /**
     * Get all rules configured in this policy.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRules(): array;

    public function isAutoOptimizeEnabled(): bool;

    public function isAutoReplaceEnabled(): bool;
}
