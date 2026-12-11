<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\MarkMerchantStatementPaid;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\VoidMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Auth\Access\AuthorizationException;

it('restricts merchant statement transitions to the actual statement owner', function (string $action, SettlementStatus $initial, SettlementStatus $expected): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => true,
    ]);

    $merchant = User::factory()->create();
    $other = User::factory()->create();
    $statement = OwnerContext::withOwner($merchant, function () use ($merchant, $initial): MerchantStatement {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create();

        return MerchantStatement::factory()->forSite($site)->forOwner($merchant)->create(['status' => $initial]);
    });
    $id = (string) $statement->getKey();

    expect(fn () => OwnerContext::withOwner($other, fn () => app($action)->execute($id)))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner(null, fn () => app($action)->execute($id)))
        ->toThrow(AuthorizationException::class)
        ->and(MerchantStatement::query()->withoutOwnerScope()->findOrFail($id)->status)->toBe($initial);

    $result = OwnerContext::withOwner($merchant, fn () => app($action)->execute($id));

    expect($result->status)->toBe($expected);
})->with([
    [IssueMerchantStatement::class, SettlementStatus::Draft, SettlementStatus::Issued],
    [IssueMerchantStatement::class, SettlementStatus::Issued, SettlementStatus::Issued],
    [MarkMerchantStatementPaid::class, SettlementStatus::Draft, SettlementStatus::Paid],
    [MarkMerchantStatementPaid::class, SettlementStatus::Paid, SettlementStatus::Paid],
    [VoidMerchantStatement::class, SettlementStatus::Draft, SettlementStatus::Void],
]);
