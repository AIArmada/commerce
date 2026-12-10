<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Payouts\Api;

interface BankAccountOperations
{
    public function bankAccountModelClass(): string;

    public function createBankAccount(string $bankCode, string $accountNumber, string $accountHolderName, string $reference): int;

    public function deleteBankAccount(int $accountId): void;

    public function bankAccountStatusLabel(?string $status): string;

    public function bankAccountStatusColor(?string $status): string;

    /** @return array<int, string> */
    public function creditableBankAccountOptions(): array;

    /** @return array<string, int> */
    public function bankAccountStatusCounts(): array;
}
