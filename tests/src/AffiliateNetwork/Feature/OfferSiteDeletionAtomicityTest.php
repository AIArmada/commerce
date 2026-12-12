<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferCoupon;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\DeleteOfferDependents;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOfferCreative;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Sites\Actions\DeleteSiteDependents;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Actions\CreateAffiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\Link;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * @return array{User, AffiliateSite, AffiliateOffer, AffiliateOfferCreative, AffiliateOfferInvitation, AffiliateOfferCoupon, AffiliateOfferLink}
 */
function offerSiteAtomicityFixture(string $domain): array
{
    $merchant = User::factory()->create();

    return OwnerContext::withOwner($merchant, function () use ($domain, $merchant): array {
        $site = AffiliateSite::factory()->verified()->forOwner($merchant)->create(['domain' => $domain]);
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'rate_base_bp' => 1000,
            'currency' => 'MYR',
            'requires_approval' => false,
            'locking_days' => 0,
        ]);
        $creative = AffiliateOfferCreative::factory()->create(['offer_id' => $offer->getKey()]);
        $invitation = AffiliateOfferInvitation::factory()->forOffer($offer)->create();
        $affiliate = app(CreateAffiliate::class)->handle(['name' => 'Atomic deletion affiliate ' . $domain], $merchant);
        $coupon = AffiliateOfferCoupon::query()->create([
            'offer_id' => $offer->getKey(),
            'site_id' => $offer->site_id,
            'affiliate_id' => $affiliate->getKey(),
            'code' => 'AC' . mb_strtoupper(mb_substr(uniqid(), -8)),
            'is_active' => true,
        ]);
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forSite($site)->create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'currency' => 'MYR',
        ]);

        return [$merchant, $site, $offer, $creative, $invitation, $coupon, $link];
    });
}

function offerSiteAtomicityDependentsExist(
    AffiliateOffer $offer,
    AffiliateOfferCreative $creative,
    AffiliateOfferInvitation $invitation,
    AffiliateOfferCoupon $coupon,
    AffiliateOfferLink $link,
): bool {
    return AffiliateOffer::query()->withoutGlobalScopes()->whereKey($offer->getKey())->exists()
        && AffiliateOfferCreative::query()->withoutGlobalScopes()->whereKey($creative->getKey())->exists()
        && AffiliateOfferInvitation::query()->withoutGlobalScopes()->whereKey($invitation->getKey())->exists()
        && AffiliateOfferCoupon::query()->withoutGlobalScopes()->whereKey($coupon->getKey())->exists()
        && AffiliateOfferLink::query()->withoutGlobalScopes()->whereKey($link->getKey())->exists()
        && Link::query()->withoutOwnerScope()->whereKey($link->link_id)->exists();
}

beforeEach(function (): void {
    config([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
    ]);
});

it('preserves an offer and its dependents when the parent offer deletion is vetoed', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('offer-veto-atomic.example');

    AffiliateOffer::deleting(static fn (): bool => false);

    OwnerContext::withOwner($merchant, function () use ($offer, $creative, $invitation, $coupon, $link, $site): void {
        expect($offer->delete())->toBeFalse()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue()
            ->and(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue();
    });
});

it('preserves a site, its offers and their dependents when the parent site deletion is vetoed', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('site-veto-atomic.example');

    AffiliateSite::deleting(static fn (): bool => false);

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link): void {
        expect($site->delete())->toBeFalse()
            ->and(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue();
    });
});

it('preserves a site and every offer when a nested offer deletion is vetoed during site deletion', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('nested-offer-veto-atomic.example');

    [$secondOffer, $secondCreative] = OwnerContext::withOwner($merchant, function () use ($site): array {
        $secondOffer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'rate_base_bp' => 1000,
            'currency' => 'MYR',
            'requires_approval' => false,
            'locking_days' => 0,
        ]);
        $secondCreative = AffiliateOfferCreative::factory()->create(['offer_id' => $secondOffer->getKey()]);

        return [$secondOffer, $secondCreative];
    });

    $offerDeletions = 0;
    AffiliateOffer::deleting(function () use (&$offerDeletions): ?bool {
        $offerDeletions++;

        return $offerDeletions >= 2 ? false : null;
    });

    expect(fn () => OwnerContext::withOwner($merchant, fn () => $site->delete()))
        ->toThrow(RuntimeException::class, 'Offer deletion was cancelled.');

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link, $secondOffer, $secondCreative): void {
        expect(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue()
            ->and(AffiliateOffer::query()->whereKey($secondOffer->getKey())->exists())->toBeTrue()
            ->and(AffiliateOfferCreative::query()->whereKey($secondCreative->getKey())->exists())->toBeTrue();
    });
});

it('preserves an offer and its dependents when a creative deletion is vetoed', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('child-veto-atomic.example');

    AffiliateOfferCreative::deleting(static fn (): bool => false);

    expect(fn () => OwnerContext::withOwner($merchant, fn () => $offer->delete()))
        ->toThrow(RuntimeException::class, 'Offer creative deletion was cancelled.');

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link): void {
        expect(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue();
    });
});

it('preserves an offer and its dependents when a later parent deleting listener throws', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('parent-exception-atomic.example');

    AffiliateOffer::deleting(static function (): bool {
        throw new RuntimeException('Parent deletion failed.');
    });

    expect(fn () => OwnerContext::withOwner($merchant, fn () => $offer->delete()))
        ->toThrow(RuntimeException::class, 'Parent deletion failed.');

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link): void {
        expect(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue();
    });
});

it('deletes an offer and all dependents on the shared connection', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('offer-success-atomic.example');

    $offer->setConnection((string) config('database.default'));

    OwnerContext::withOwner($merchant, function () use ($offer, $creative, $invitation, $coupon, $link, $site): void {
        expect($offer->delete())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeFalse()
            ->and(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue();
    });
});

it('deletes a site, its offers and all dependents on success', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('site-success-atomic.example');

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link): void {
        expect($site->delete())->toBeTrue()
            ->and(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeFalse()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeFalse();
    });
});

it('rejects foreign-owner offer and site deletion without deleting dependents', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('foreign-owner-atomic.example');
    $foreignOwner = User::factory()->create();

    expect(fn () => OwnerContext::withOwner($foreignOwner, fn () => $offer->delete()))
        ->toThrow(RuntimeException::class);

    expect(fn () => OwnerContext::withOwner($foreignOwner, fn () => $site->delete()))
        ->toThrow(AuthorizationException::class);

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link): void {
        expect(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue();
    });
});

it('rejects offer dependent deletion on a mismatched connection without deleting dependents', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('offer-connection-atomic.example');

    config(['database.connections.affiliate_atomic_other' => config('database.connections.testing')]);

    expect(fn () => OwnerContext::withOwner($merchant, fn () => app(DeleteOfferDependents::class)->execute((string) $offer->getKey(), DB::connection('affiliate_atomic_other'))))
        ->toThrow(LogicException::class, 'shared database connection');

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link): void {
        expect(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue();
    });
});

it('rejects site deletion on a mismatched connection without deleting offers or dependents', function (): void {
    [$merchant, $site, $offer, $creative, $invitation, $coupon, $link] = offerSiteAtomicityFixture('site-connection-atomic.example');

    config(['database.connections.affiliate_atomic_other' => config('database.connections.testing')]);
    $site->setConnection('affiliate_atomic_other');

    expect(fn () => OwnerContext::withOwner($merchant, fn () => $site->delete()))
        ->toThrow(LogicException::class, 'shared database connection');

    OwnerContext::withOwner($merchant, function () use ($site, $offer, $creative, $invitation, $coupon, $link): void {
        expect(AffiliateSite::query()->whereKey($site->getKey())->exists())->toBeTrue()
            ->and(offerSiteAtomicityDependentsExist($offer, $creative, $invitation, $coupon, $link))->toBeTrue();
    });
});

it('rejects direct cleanup of foreign and global sites even when they have no offers', function (): void {
    config(['affiliate-network.owner.include_global' => true]);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $foreign = OwnerContext::withOwner($other, fn () => AffiliateSite::factory()->forOwner($other)->create());
    $global = OwnerContext::withOwner(null, fn () => AffiliateSite::factory()->create());

    OwnerContext::withOwner($owner, function () use ($foreign, $global): void {
        foreach ([$foreign, $global] as $site) {
            expect(fn () => app(DeleteSiteDependents::class)->execute((string) $site->getKey()))
                ->toThrow(ModelNotFoundException::class);
        }
    });

    expect(AffiliateSite::query()->withoutGlobalScopes()->whereKey([$foreign->getKey(), $global->getKey()])->count())->toBe(2);
});
