<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\IssueMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\RecordMerchantPayment;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\VoidMerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\MerchantReceivables;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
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
            $factory = $factory->paid('WIRE-OWNER');
        }

        return $factory->create([
            'status' => $initial,
            'commission_minor' => 1000,
        ]);
    });
    $id = (string) $statement->getKey();

    $arguments = $action === RecordMerchantPayment::class ? [$id, 'WIRE-OWNER'] : [$id];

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
    [RecordMerchantPayment::class, SettlementStatus::Issued, SettlementStatus::Paid],
    [RecordMerchantPayment::class, SettlementStatus::Paid, SettlementStatus::Paid],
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

    $merchantReceivables = OwnerContext::withOwner($merchant, fn (): array => app(MerchantReceivables::class)->execute());
    $otherReceivables = OwnerContext::withOwner($other, fn (): array => app(MerchantReceivables::class)->execute());
    $creatorReceivables = OwnerContext::withOwner($creator, fn (): array => app(MerchantReceivables::class)->execute());

    $globalReceivables = OwnerContext::withOwner(null, fn (): array => app(MerchantReceivables::class)->execute());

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

it('bills late posted prior-period obligations exactly once without including pending or future legs', function (): void {
    $site = AffiliateSite::factory()->verified()->create();
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $old = CarbonImmutable::parse('2026-08-10T12:00:00Z');
    $current = CarbonImmutable::parse('2026-10-10T12:00:00Z');
    $oldLeg = NetworkConversionLeg::factory()->forOffer($offer)->create(['occurred_at' => $old, 'commission_minor' => 1000, 'payout_minor' => 1000]);
    $currentLeg = NetworkConversionLeg::factory()->forOffer($offer)->create(['occurred_at' => $current, 'commission_minor' => 2000, 'payout_minor' => 2000]);
    $late = NetworkConversionLeg::factory()->forOffer($offer)->pending()->create(['occurred_at' => $old, 'commission_minor' => 3000, 'payout_minor' => 3000]);
    $future = NetworkConversionLeg::factory()->forOffer($offer)->create(['occurred_at' => $current->addMonth(), 'commission_minor' => 4000, 'payout_minor' => 4000]);

    $arguments = ['--period-end' => '2026-10-31T23:59:59Z', '--issue' => true];

    $this->artisan('affiliate-network:generate-statements', $arguments)->assertSuccessful();

    $first = MerchantStatement::query()->sole();
    expect($first->commission_minor)->toBe(3000)
        ->and($first->period_start->toDateString())->toBe('2026-08-01')
        ->and($first->status)->toBe(SettlementStatus::Issued)
        ->and($oldLeg->fresh()->statement_id)->toBe($first->id)
        ->and($currentLeg->fresh()->statement_id)->toBe($first->id)
        ->and($late->fresh()->statement_id)->toBeNull()
        ->and($future->fresh()->statement_id)->toBeNull();

    $late->forceFill(['status' => LegStatus::Posted])->save();

    $this->artisan('affiliate-network:generate-statements', $arguments)->assertSuccessful();
    $this->artisan('affiliate-network:generate-statements', $arguments)->assertSuccessful();

    $second = MerchantStatement::query()->whereKeyNot($first->id)->sole();
    expect($second->commission_minor)->toBe(3000)
        ->and($late->fresh()->statement_id)->toBe($second->id)
        ->and($first->fresh()->commission_minor)->toBe(3000)
        ->and($future->fresh()->statement_id)->toBeNull()
        ->and(MerchantStatement::query()->count())->toBe(2);
});

it('honors an explicitly bounded statement period and rejects an inverted period', function (): void {
    $site = AffiliateSite::factory()->verified()->create();
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $before = NetworkConversionLeg::factory()->forOffer($offer)->create(['occurred_at' => CarbonImmutable::parse('2026-09-30T12:00:00Z')]);
    $inside = NetworkConversionLeg::factory()->forOffer($offer)->create(['occurred_at' => CarbonImmutable::parse('2026-10-01T12:00:00Z')]);

    $this->artisan('affiliate-network:generate-statements', ['--period-start' => '2026-11-01T00:00:00Z', '--period-end' => '2026-10-31T23:59:59Z'])->assertFailed();
    $this->artisan('affiliate-network:generate-statements', ['--period-start' => '2026-10-01T00:00:00Z', '--period-end' => '2026-10-31T23:59:59Z'])->assertSuccessful();

    expect($before->fresh()->statement_id)->toBeNull()
        ->and($inside->fresh()->statement_id)->toBe(MerchantStatement::query()->sole()->id);
});

it('refuses statement generation for another owner or explicit global context', function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
    ]);
    $merchant = User::factory()->create();
    $other = User::factory()->create();
    $site = OwnerContext::withOwner($merchant, fn (): AffiliateSite => AffiliateSite::factory()->verified()->forOwner($merchant)->create());
    $leg = OwnerContext::withOwner($merchant, function () use ($merchant, $site): NetworkConversionLeg {
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
        $affiliate = Affiliate::forceCreate([
            'code' => 'STMT' . uniqid(),
            'handle' => 'statement-' . uniqid(),
            'name' => 'Statement owner affiliate',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
            'owner_type' => $merchant->getMorphClass(),
            'owner_id' => (string) $merchant->getKey(),
        ]);

        return NetworkConversionLeg::factory()->forOffer($offer)->create([
            'affiliate_id' => (string) $affiliate->getKey(),
        ]);
    });

    $generate = fn (): MerchantStatement => app(GenerateMerchantStatement::class)->execute(
        (string) $site->getKey(),
        'MYR',
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect(fn () => OwnerContext::withOwner($other, $generate))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => OwnerContext::withOwner(null, $generate))
        ->toThrow(AuthorizationException::class)
        ->and(MerchantStatement::query()->withoutOwnerScope()->where('site_id', $site->getKey())->count())->toBe(0);

    $statement = OwnerContext::withOwner($merchant, $generate);

    expect($statement->site_id)->toBe($site->getKey())
        ->and($leg->fresh()->statement_id)->toBe($statement->getKey())
        ->and(MerchantStatement::query()->withoutOwnerScope()->where('site_id', $site->getKey())->count())->toBe(1);
});
