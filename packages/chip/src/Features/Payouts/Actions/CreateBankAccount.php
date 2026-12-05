<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\Payouts\Actions;

use AIArmada\Chip\Features\Payouts\Models\BankAccount;
use AIArmada\Chip\Services\ChipSendService;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;

final readonly class CreateBankAccount
{
    public function __construct(private ChipSendService $send) {}

    public function handle(string $bankCode, string $accountNumber, string $accountHolderName, string $reference): BankAccount
    {
        $owner = null;

        if (OwnerScopeConfigFactory::fromConfig('chip.owner')->enabled) {
            $owner = OwnerContext::resolve();
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        $remote = $this->send->createBankAccount($bankCode, $accountNumber, $accountHolderName, $reference);
        $account = new BankAccount;
        $attributes = $remote->toArray();
        unset($attributes['deleted_at']);
        $account->fill(array_replace($attributes, [
            'reference' => $remote->reference ?? $reference,
            'revoked_at' => $remote->getDeletedAt(),
        ]));

        if ($owner !== null) {
            $account->assignOwner($owner);
        }

        $account->save();

        return $account;
    }
}
