<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\MarkMerchantStatementPaid;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\VoidMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Queries\MerchantReceivablesQuery;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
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

        $factory = MerchantStatement::factory()->forSite($site)->forOwner($merchant);

        if ($initial === SettlementStatus::Paid) {
            $factory = $factory->paid();
        }

        return $factory->create([
            'status' => $initial,
            'commission_minor' => 1000,
            'payment_reference' => $initial === SettlementStatus::Paid ? 'WIRE-OWNER' : null,
        ]);
    });
    $id = (string) $statement->getKey();

    $arguments = $action === MarkMerchantStatementPaid::class ? [$id, 'WIRE-OWNER'] : [$id];

    expect(fn () => OwnerContext::withOwner($other, fn () => app($action)->execute(...$arguments)))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner(null, fn () => app($action)->execute(...$arguments)))
        ->toThrow(AuthorizationException::class)
        ->and(MerchantStatement::query()->withoutOwnerScope()->findOrFail($id)->status)->toBe($initial);

    $result = OwnerContext::withOwner($merchant, fn () => app($action)->execute(...$arguments));

    expect($result->status)->toBe($expected);
})->with([
    [IssueMerchantStatement::class, SettlementStatus::Draft, SettlementStatus::Issued],
    [IssueMerchantStatement::class, SettlementStatus::Issued, SettlementStatus::Issued],
    [MarkMerchantStatementPaid::class, SettlementStatus::Issued, SettlementStatus::Paid],
    [MarkMerchantStatementPaid::class, SettlementStatus::Paid, SettlementStatus::Paid],
    [VoidMerchantStatement::class, SettlementStatus::Draft, SettlementStatus::Void],
]);

it('voids only the authorized statement while preserving unrelated creator legs', function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
    ]);

    $creator = User::factory()->create();
    $affiliate = OwnerContext::withOwner($creator, fn (): Affiliate => Affiliate::forceCreate([
        'code' => 'STMT' . uniqid(),
        'handle' => 'statement-' . uniqid(),
        'name' => 'Statement creator',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'owner_type' => $creator->getMorphClass(),
        'owner_id' => (string) $creator->getKey(),
    ]));

    $generate = function (User $merchant) use ($creator, $affiliate): array {
        $offer = OwnerContext::withOwner($merchant, function () use ($merchant): AffiliateOffer {
            $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create([
                'require_settled_for_payout' => true,
            ]);

            return AffiliateOffer::factory()->published()->forSite($site)->create([
                'rate_base_bp' => 1000,
                'currency' => 'MYR',
                'requires_approval' => false,
                'locking_days' => 0,
                'network_fee_bp' => 2000,
            ]);
        });

        $reference = 'STMT-' . uniqid();
        $leg = OwnerContext::withOwner($creator, fn (): NetworkConversionLeg => app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: $reference,
            externalCommission: externalNetworkCommission((string) $offer->getKey(), $reference, 1000, 'MYR'),
        ));

        $statement = OwnerContext::withOwner($merchant, fn (): MerchantStatement => app(GenerateMerchantStatement::class)->execute(
            (string) $offer->site_id,
            'MYR',
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        ));

        return [$statement, $leg];
    };

    $merchant = User::factory()->create();
    $other = User::factory()->create();
    [$statement, $leg] = $generate($merchant);
    [$otherStatement, $otherLeg] = $generate($other);

    expect($leg->fresh()->statement_id)->toBe($statement->getKey())
        ->and($otherLeg->fresh()->statement_id)->toBe($otherStatement->getKey());

    expect(fn () => OwnerContext::withOwner($other, fn () => app(VoidMerchantStatement::class)->execute((string) $statement->getKey())))
        ->toThrow(AuthorizationException::class)
        ->and($leg->fresh()->statement_id)->toBe($statement->getKey());

    OwnerContext::withOwner($merchant, fn () => app(VoidMerchantStatement::class)->execute((string) $statement->getKey()));

    expect($statement->fresh()->status)->toBe(SettlementStatus::Void)
        ->and($leg->fresh()->statement_id)->toBeNull()
        ->and($otherStatement->fresh()->status)->toBe(SettlementStatus::Draft)
        ->and($otherLeg->fresh()->statement_id)->toBe($otherStatement->getKey());

    OwnerContext::withOwner($other, fn () => app(IssueMerchantStatement::class)->execute((string) $otherStatement->getKey()));

    $globalStatement = OwnerContext::withOwner(null, fn (): MerchantStatement => MerchantStatement::factory()->issued()->create([
        'commission_minor' => 9000,
        'currency' => 'MYR',
    ]));
    config(['affiliate-network.owner.include_global' => true]);

    $merchantReceivables = OwnerContext::withOwner($merchant, fn (): array => app(MerchantReceivablesQuery::class)->execute());
    $otherReceivables = OwnerContext::withOwner($other, fn (): array => app(MerchantReceivablesQuery::class)->execute());
    $creatorReceivables = OwnerContext::withOwner($creator, fn (): array => app(MerchantReceivablesQuery::class)->execute());

    $globalReceivables = OwnerContext::withOwner(null, fn (): array => app(MerchantReceivablesQuery::class)->execute());

    expect($globalReceivables['outstanding'])->toHaveCount(1)
        ->and($globalReceivables['outstanding'][$globalStatement->site_id . '|MYR']['commission_minor'])->toBe(9000)
        ->and($merchantReceivables['unbilled'])->toHaveCount(1)
        ->and($merchantReceivables['unbilled'][$statement->site_id . '|MYR']['commission_minor'])->toBe(1000)
        ->and($merchantReceivables['outstanding'])->toBe([])
        ->and($otherReceivables['unbilled'])->toBe([])
        ->and($otherReceivables['outstanding'])->toHaveCount(1)
        ->and($otherReceivables['outstanding'][$otherStatement->site_id . '|MYR']['commission_minor'])->toBe(1000)
        ->and($otherReceivables['outstanding'][$otherStatement->site_id . '|MYR']['fee_minor'])->toBe(200)
        ->and($otherReceivables['outstanding'][$otherStatement->site_id . '|MYR']['payout_minor'])->toBe(800)
        ->and($creatorReceivables)->toBe(['unbilled' => [], 'outstanding' => []]);
});
