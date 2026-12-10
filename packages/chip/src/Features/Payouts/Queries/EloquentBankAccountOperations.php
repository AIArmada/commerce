<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Payouts\Queries;

use AIArmada\Chip\Features\Payouts\Actions\CreateBankAccount;
use AIArmada\Chip\Features\Payouts\Actions\DeleteBankAccount;
use AIArmada\Chip\Features\Payouts\Api\BankAccountOperations;
use AIArmada\Chip\Features\Payouts\Models\BankAccount;
use AIArmada\CommerceSupport\Support\OwnerContext;

final readonly class EloquentBankAccountOperations implements BankAccountOperations
{
    public function __construct(
        private CreateBankAccount $createBankAccount,
        private DeleteBankAccount $deleteBankAccount,
    ) {}

    public function bankAccountModelClass(): string
    {
        return BankAccount::class;
    }

    public function createBankAccount(string $bankCode, string $accountNumber, string $accountHolderName, string $reference): int
    {
        $account = $this->createBankAccount->handle(
            bankCode: $bankCode,
            accountNumber: $accountNumber,
            accountHolderName: $accountHolderName,
            reference: $reference,
        );

        return (int) $account->getKey();
    }

    public function deleteBankAccount(int $accountId): void
    {
        $this->deleteBankAccount->handle($accountId);
    }

    public function bankAccountStatusLabel(?string $status): string
    {
        $account = new BankAccount;
        $account->forceFill(['status' => $status]);

        return $account->statusLabel();
    }

    public function bankAccountStatusColor(?string $status): string
    {
        $account = new BankAccount;
        $account->forceFill(['status' => $status]);

        return $account->statusColor();
    }

    /**
     * @return array<int, string>
     */
    public function creditableBankAccountOptions(): array
    {
        return BankAccount::query()
            ->forOwner(OwnerContext::CURRENT, false)
            ->where('status', 'verified')
            ->where('is_crediting_account', true)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'account_number', 'bank_code'])
            ->mapWithKeys(fn (BankAccount $account): array => [
                (int) $account->getKey() => sprintf(
                    '%s - %s (%s)',
                    $account->name ?? 'Unknown',
                    $account->account_number ?? 'N/A',
                    $account->bank_code ?? 'N/A'
                ),
            ])
            ->toArray();
    }

    /**
     * @return array<string, int>
     */
    public function bankAccountStatusCounts(): array
    {
        $rows = BankAccount::query()
            ->forOwner()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->get();

        $counts = ['Active' => 0, 'Pending' => 0, 'Rejected' => 0, 'Other' => 0];

        foreach ($rows as $row) {
            $label = match ($row->status) {
                'active', 'approved' => 'Active',
                'pending', 'verifying' => 'Pending',
                'rejected', 'disabled' => 'Rejected',
                default => 'Other',
            };

            $counts[$label] += (int) $row->getAttribute('aggregate');
        }

        return $counts;
    }
}
