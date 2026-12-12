<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Attribution\Actions\DeleteOfferLinks;
use AIArmada\AffiliateNetwork\Features\Attribution\Actions\RevokeOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\DeleteOfferDependents;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\DeleteOfferEnrollments;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\Link;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** @return array{User, AffiliateOffer, AffiliateOfferLink} */
function createOfferDependentOwnershipFixture(string $domain): array
{
    $merchant = User::factory()->create();
    $creator = User::factory()->create();

    $offer = OwnerContext::withOwner($merchant, function () use ($domain, $merchant): AffiliateOffer {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => $domain]);

        return AffiliateOffer::factory()->published()->forSite($site)->create([
            'rate_base_bp' => 1000,
            'currency' => 'MYR',
            'requires_approval' => false,
            'locking_days' => 0,
        ]);
    });

    $link = OwnerContext::withOwner($creator, function () use ($creator, $offer): AffiliateOfferLink {
        $affiliate = Affiliate::forceCreate([
            'code' => 'DEP' . uniqid(),
            'handle' => 'dependent-' . uniqid(),
            'name' => 'Offer creator',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
            'owner_type' => $creator->getMorphClass(),
            'owner_id' => (string) $creator->getKey(),
        ]);

        return AffiliateOfferLink::factory()->forOffer($offer)->forAffiliateId((string) $affiliate->getKey())->create(['currency' => 'MYR']);
    });

    return [$merchant, $offer, $link];
}

beforeEach(function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
    ]);
});

it('rejects direct offer dependent deletion by a different owner', function (string $action): void {
    [$merchant] = createOfferDependentOwnershipFixture('dependent-owner-a.example');
    [, $offer, $link] = createOfferDependentOwnershipFixture('dependent-owner-b.example');

    expect(fn () => OwnerContext::withOwner($merchant, fn () => app($action)->execute((string) $offer->getKey())))
        ->toThrow(ModelNotFoundException::class);

    expect(AffiliateOfferLink::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeTrue()
        ->and(Link::query()->withoutOwnerScope()->whereKey($link->link_id)->exists())->toBeTrue()
        ->and(AffiliateOffer::query()->withoutOwnerScope()->whereKey($offer->getKey())->exists())->toBeTrue();
})->with([
    DeleteOfferLinks::class,
    DeleteOfferDependents::class,
    DeleteOfferEnrollments::class,
]);

it('allows owner-authorized offer deletion and preserves other owner links', function (): void {
    [$merchant, $offer, $link] = createOfferDependentOwnershipFixture('dependent-owner-c.example');
    [, $otherOffer, $otherLink] = createOfferDependentOwnershipFixture('dependent-owner-d.example');

    OwnerContext::withOwner($merchant, function () use ($offer): void {
        AffiliateOffer::query()->whereKey($offer->getKey())->firstOrFail()->delete();
    });

    expect(AffiliateOfferLink::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeFalse()
        ->and(Link::query()->withoutOwnerScope()->whereKey($link->link_id)->exists())->toBeFalse()
        ->and(AffiliateOfferLink::query()->withoutOwnerScope()->whereKey($otherLink->getKey())->exists())->toBeTrue()
        ->and(Link::query()->withoutOwnerScope()->whereKey($otherLink->link_id)->exists())->toBeTrue()
        ->and(AffiliateOffer::query()->withoutOwnerScope()->whereKey($otherOffer->getKey())->exists())->toBeTrue();
});

it('rejects cross-owner coupon revocation and permits the merchant to revoke', function (): void {
    [$merchant, $offer, $link] = createOfferDependentOwnershipFixture('coupon-owner.example');
    $foreignOwner = User::factory()->create();

    $coupon = OwnerContext::withOwner($merchant, fn (): AffiliateOfferCoupon => AffiliateOfferCoupon::query()->create([
        'offer_id' => $offer->getKey(),
        'site_id' => $offer->site_id,
        'affiliate_id' => $link->affiliate_id,
        'code' => 'OWNERCOUPON',
        'is_active' => true,
    ]));

    expect(fn () => OwnerContext::withOwner($foreignOwner, fn () => app(RevokeOfferCoupon::class)->execute((string) $coupon->getKey())))
        ->toThrow(ModelNotFoundException::class);

    expect(AffiliateOfferCoupon::query()->withoutOwnerScope()->whereKey($coupon->getKey())->firstOrFail()->is_active)->toBeTrue();

    OwnerContext::withOwner($merchant, function () use ($coupon): void {
        app(RevokeOfferCoupon::class)->execute((string) $coupon->getKey());
        app(RevokeOfferCoupon::class)->execute((string) $coupon->getKey());
    });

    expect(AffiliateOfferCoupon::query()->withoutOwnerScope()->whereKey($coupon->getKey())->firstOrFail()->is_active)->toBeFalse();
});

it('preserves the offer dependents when a creative deletion is cancelled', function (): void {
    [$merchant, $offer, $link] = createOfferDependentOwnershipFixture('creative-veto.example');

    OwnerContext::withOwner($merchant, function () use ($offer): void {
        $creative = AffiliateOfferCreative::factory()->create(['offer_id' => $offer->getKey()]);
        AffiliateOfferCreative::deleting(static fn (): bool => false);

        expect(fn () => app(DeleteOfferDependents::class)->execute((string) $offer->getKey()))
            ->toThrow(RuntimeException::class, 'Offer creative deletion was cancelled.');

        expect(AffiliateOfferCreative::query()->whereKey($creative->getKey())->exists())->toBeTrue();
    });

    expect(AffiliateOfferLink::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeTrue()
        ->and(Link::query()->withoutOwnerScope()->whereKey($link->link_id)->exists())->toBeTrue();
});
