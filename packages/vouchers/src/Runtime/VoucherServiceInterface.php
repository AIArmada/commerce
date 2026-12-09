<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Runtime;

use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherUsageData;
use AIArmada\Vouchers\Data\VoucherValidationResult;
use AIArmada\Vouchers\Data\WalletClaimData;
use Akaunting\Money\Money;
use Illuminate\Database\Eloquent\Model;

interface VoucherServiceInterface
{
    public function find(string $code, ?string $voucherId = null): ?VoucherData;

    public function findOrFail(string $code): VoucherData;

    public function invalidate(string $code): void;

    /**
     * Create a new voucher.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): VoucherData;

    /**
     * Update an existing voucher.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(string $code, array $data): VoucherData;

    public function delete(string $code): bool;

    /**
     * Validate a voucher for checkout.
     *
     * @param  mixed  $cart  Cart object or context array
     */
    public function validate(string $code, mixed $cart): VoucherValidationResult;

    public function getRemainingUses(string $code): int;

    /**
     * Record voucher usage after redemption.
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public function recordUsage(
        string $code,
        Money $discountAmount,
        ?string $channel = null,
        ?array $metadata = null,
        ?Model $redeemedBy = null,
        ?string $notes = null,
        ?string $voucherId = null,
    ): void;

    /**
     * Get usage history for a voucher.
     *
     * @return list<VoucherUsageData>
     */
    public function getUsageHistory(string $code, int $limit = 100): array;

    /**
     * Add a voucher to a user's wallet.
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public function addToWallet(string $code, Model $holder, ?array $metadata = null): WalletClaimData;

    public function removeFromWallet(string $code, Model $holder): bool;

    public function reserve(string $code, string $sessionId, ?string $voucherId = null): void;

    /**
     * Release a voucher reservation.
     *
     * @param  string|null  $sessionId  When provided, only releases that session's reservation
     */
    public function release(string $code, ?string $sessionId = null, ?string $voucherId = null): void;

    public function redeem(
        string $code,
        string $orderId,
        ?int $discountAmount = null,
        ?string $currency = null,
        ?string $voucherId = null,
    ): void;
}
