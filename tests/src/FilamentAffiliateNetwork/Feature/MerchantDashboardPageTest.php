<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliateNetwork\Features\Dashboard\EntryPoints\Filament\Pages\MerchantDashboardPage;

describe('MerchantDashboardPage', function (): void {
    test('owner-enabled site counts stay inside the current merchant owner', function (): void {
        config(['affiliate-network.owner.enabled' => true]);

        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();

        OwnerContext::withOwner($ownerA, fn () => AffiliateSite::factory()->verified()->forOwner($ownerA)->create());
        OwnerContext::withOwner($ownerB, fn () => AffiliateSite::factory()->verified()->forOwner($ownerB)->create());
        OwnerContext::withOwner(null, fn () => AffiliateSite::factory()->verified()->create());

        $page = app(MerchantDashboardPage::class);

        $counts = OwnerContext::withOwner($ownerA, fn (): array => [
            $page->getSitesCount(),
            $page->getVerifiedSitesCount(),
        ]);

        expect($counts)->toBe([1, 1]);
    });

    test('pending lock count excludes adjustment companions', function (): void {
        $site = AffiliateSite::factory()->verified()->create();
        $offer = AffiliateOffer::factory()->forSite($site)->create();
        $root = NetworkConversionLeg::factory()->create([
            'offer_id' => $offer->getKey(),
            'site_id' => $site->getKey(),
            'status' => LegStatus::Pending,
        ]);
        NetworkConversionLeg::factory()->create([
            'offer_id' => $offer->getKey(),
            'site_id' => $site->getKey(),
            'affiliate_id' => $root->affiliate_id,
            'parent_leg_id' => $root->getKey(),
            'adjustment_sequence' => 1,
            'status' => LegStatus::Pending,
        ]);

        expect(app(MerchantDashboardPage::class)->getPendingLegsCount())->toBe(1);
    });

    test('pending lock count stays inside the current merchant owner', function (): void {
        config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => false]);

        $ownerA = User::factory()->create();
        $ownerB = User::factory()->create();
        $siteA = OwnerContext::withOwner($ownerA, fn () => AffiliateSite::factory()->verified()->forOwner($ownerA)->create());
        $siteB = OwnerContext::withOwner($ownerB, fn () => AffiliateSite::factory()->verified()->forOwner($ownerB)->create());
        $offerA = OwnerContext::withOwner($ownerA, fn () => AffiliateOffer::factory()->forSite($siteA)->create());
        $offerB = OwnerContext::withOwner($ownerB, fn () => AffiliateOffer::factory()->forSite($siteB)->create());
        $affiliateA = OwnerContext::withOwner($ownerA, fn (): Affiliate => Affiliate::forceCreate([
            'code' => 'DASH-A-' . uniqid(),
            'handle' => 'dash-a-' . uniqid(),
            'name' => 'Dashboard Affiliate A',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
            'owner_type' => $ownerA->getMorphClass(),
            'owner_id' => (string) $ownerA->getKey(),
        ]));
        $affiliateB = OwnerContext::withOwner($ownerB, fn (): Affiliate => Affiliate::forceCreate([
            'code' => 'DASH-B-' . uniqid(),
            'handle' => 'dash-b-' . uniqid(),
            'name' => 'Dashboard Affiliate B',
            'status' => 'active',
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'MYR',
            'owner_type' => $ownerB->getMorphClass(),
            'owner_id' => (string) $ownerB->getKey(),
        ]));
        OwnerContext::withOwner($ownerA, fn () => NetworkConversionLeg::factory()->create([
            'offer_id' => $offerA->getKey(),
            'site_id' => $siteA->getKey(),
            'affiliate_id' => (string) $affiliateA->getKey(),
            'status' => LegStatus::Pending,
        ]));
        OwnerContext::withOwner($ownerB, fn () => NetworkConversionLeg::factory()->create([
            'offer_id' => $offerB->getKey(),
            'site_id' => $siteB->getKey(),
            'affiliate_id' => (string) $affiliateB->getKey(),
            'status' => LegStatus::Pending,
        ]));

        expect(OwnerContext::withOwner($ownerA, fn (): int => app(MerchantDashboardPage::class)->getPendingLegsCount()))->toBe(1)
            ->and(OwnerContext::withOwner($ownerB, fn (): int => app(MerchantDashboardPage::class)->getPendingLegsCount()))->toBe(1);
    });

    test('merchant dashboard does not embed network-wide widgets', function (): void {
        $page = app(MerchantDashboardPage::class);

        $method = new ReflectionMethod($page, 'getHeaderWidgets');

        expect($method->invoke($page))->toBe([]);
    });
});
