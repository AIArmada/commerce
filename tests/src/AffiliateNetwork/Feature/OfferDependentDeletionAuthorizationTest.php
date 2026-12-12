<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Attribution\Actions\DeleteOfferLinks;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Actions\DeleteOfferDependents;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\DeleteOfferEnrollments;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferInvitation;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Actions\CreateAffiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Models\Link;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * @return array{User, AffiliateOffer, AffiliateOfferLink, AffiliateOfferInvitation}
 */
function offerDeletionFixtures(string $domain): array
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
        $affiliate = app(CreateAffiliate::class)->handle(['name' => 'Offer deletion affiliate ' . $domain], $merchant);
        $link = AffiliateOfferLink::factory()->forOffer($offer)->forSite($site)->create([
            'affiliate_id' => (string) $affiliate->getKey(),
            'currency' => 'MYR',
        ]);
        $invitation = AffiliateOfferInvitation::factory()->forOffer($offer)->create();

        return [$merchant, $offer, $link, $invitation];
    });
}

it('requires the owning offer for direct dependent deletion and permits the authorized cascade', function (): void {
    config()->set([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => false,
    ]);

    [$merchantA, $offerA, $linkA, $invitationA] = offerDeletionFixtures('offer-deletion-a.example');
    [$merchantB, $offerB, $linkB, $invitationB] = offerDeletionFixtures('offer-deletion-b.example');

    OwnerContext::withOwner($merchantA, function () use ($offerB): void {
        foreach ([DeleteOfferLinks::class, DeleteOfferEnrollments::class, DeleteOfferDependents::class] as $action) {
            expect(fn () => app($action)->execute((string) $offerB->getKey()))
                ->toThrow(ModelNotFoundException::class);
        }
    });

    OwnerContext::withOwner($merchantB, function () use ($offerB, $linkB, $invitationB): void {
        expect(AffiliateOffer::query()->whereKey($offerB->getKey())->exists())->toBeTrue()
            ->and(AffiliateOfferLink::query()->whereKey($linkB->getKey())->exists())->toBeTrue()
            ->and(AffiliateOfferInvitation::query()->whereKey($invitationB->getKey())->exists())->toBeTrue()
            ->and(Link::query()->whereKey($linkB->link_id)->exists())->toBeTrue();
    });

    OwnerContext::withOwner($merchantA, function () use ($offerA, $linkA, $invitationA): void {
        app(DeleteOfferLinks::class)->execute((string) $offerA->getKey());

        expect(AffiliateOfferLink::query()->whereKey($linkA->getKey())->exists())->toBeFalse()
            ->and(Link::query()->whereKey($linkA->link_id)->exists())->toBeFalse()
            ->and(AffiliateOfferInvitation::query()->whereKey($invitationA->getKey())->exists())->toBeTrue();

        app(DeleteOfferEnrollments::class)->execute((string) $offerA->getKey());

        expect(AffiliateOfferInvitation::query()->whereKey($invitationA->getKey())->exists())->toBeFalse()
            ->and(AffiliateOffer::query()->whereKey($offerA->getKey())->firstOrFail()->delete())->toBeTrue();
    });

    OwnerContext::withOwner($merchantB, function () use ($offerB, $linkB, $invitationB): void {
        expect(AffiliateOffer::query()->whereKey($offerB->getKey())->firstOrFail()->delete())->toBeTrue();
        expect(AffiliateOfferLink::query()->whereKey($linkB->getKey())->exists())->toBeFalse()
            ->and(Link::query()->whereKey($linkB->link_id)->exists())->toBeFalse()
            ->and(AffiliateOfferInvitation::query()->whereKey($invitationB->getKey())->exists())->toBeFalse();
    });
});

it('does not allow tenant cascades to delete globally shared offers', function (): void {
    config()->set([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => true,
    ]);

    $site = OwnerContext::withOwner(null, fn (): AffiliateSite => AffiliateSite::factory()
        ->verified()
        ->create(['domain' => 'global-offer-deletion.example']));

    $offer = OwnerContext::withOwner(null, fn (): AffiliateOffer => AffiliateOffer::factory()
        ->published()
        ->forSite($site)
        ->create([
            'rate_base_bp' => 1000,
            'currency' => 'MYR',
            'requires_approval' => false,
            'locking_days' => 0,
        ]));

    $merchant = User::factory()->create();

    OwnerContext::withOwner($merchant, function () use ($offer): void {
        expect(AffiliateOffer::query()->whereKey($offer->getKey())->exists())->toBeTrue();

        foreach ([DeleteOfferLinks::class, DeleteOfferEnrollments::class, DeleteOfferDependents::class] as $action) {
            expect(fn () => app($action)->execute((string) $offer->getKey()))
                ->toThrow(ModelNotFoundException::class);
        }
    });

    OwnerContext::withOwner(null, function () use ($offer): void {
        expect(AffiliateOffer::query()->whereKey($offer->getKey())->exists())->toBeTrue();
    });
});
