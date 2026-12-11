<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Attribution\Actions\DeleteOfferLinks;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\DeleteOfferDependents;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\DeleteOfferEnrollments;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** @return array{User, AffiliateOffer, AffiliateOfferLink} */
function createOfferDependentOwnershipFixture(string $domain): array
{
    $merchant = User::factory()->create();

    [$offer, $link] = OwnerContext::withOwner($merchant, function () use ($domain, $merchant): array {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => $domain]);
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'rate_base_bp' => 1000,
            'currency' => 'MYR',
            'requires_approval' => false,
            'locking_days' => 0,
        ]);
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forSite($site)->create(['currency' => 'MYR']);

        return [$offer, $link];
    });

    return [$merchant, $offer, $link];
}

beforeEach(function (): void {
    config()->set('affiliate-network.owner.enabled', true);
});

it('rejects direct offer dependent deletion by a different owner', function (string $action): void {
    [$merchant] = createOfferDependentOwnershipFixture('dependent-owner-a.example');
    [, $offer, $link] = createOfferDependentOwnershipFixture('dependent-owner-b.example');

    expect(fn () => OwnerContext::withOwner($merchant, fn () => app($action)->execute((string) $offer->getKey())))
        ->toThrow(ModelNotFoundException::class);

    expect(AffiliateOfferLink::query()->withoutOwnerScope()->whereKey($link->getKey())->exists())->toBeTrue()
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
        ->and(AffiliateOfferLink::query()->withoutOwnerScope()->whereKey($otherLink->getKey())->exists())->toBeTrue()
        ->and(AffiliateOffer::query()->withoutOwnerScope()->whereKey($otherOffer->getKey())->exists())->toBeTrue();
});
