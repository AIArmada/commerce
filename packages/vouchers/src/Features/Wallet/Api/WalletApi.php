<?php

declare(strict_types=1);

namespace AIArmada\Vouchers\Features\Wallet\Api;

interface WalletApi
{
    public function walletModelClass(): string;

    /** @return array{total: int, claimed: int, redeemed: int, available: int, unique_vouchers: int, unique_holders: int, trend: array<int, int>} */
    public function walletOverviewStatistics(): array;
}
