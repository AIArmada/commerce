<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;

final class NetworkOwnerScopeDisabledSite extends AffiliateSite
{
    protected static bool $ownerScopeEnabled = false;
}

final class NetworkOwnerScopeCustomColumnsSite extends AffiliateSite
{
    protected static string $ownerScopeOwnerTypeColumn = 'host_owner_type';

    protected static string $ownerScopeOwnerIdColumn = 'host_owner_id';
}

it('honors a configured site model disabling related owner scoping for reads and writes', function (): void {
    config()->set([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliate-network.models.site' => NetworkOwnerScopeDisabledSite::class,
    ]);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $site = OwnerContext::withOwner($owner, fn (): AffiliateSite => AffiliateSite::factory()->verified()->forOwner($owner)->create());

    OwnerContext::withOwner($other, function () use ($site): void {
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create();

        expect(AffiliateOffer::query()->whereKey($offer->getKey())->exists())->toBeTrue();
        expect($offer->delete())->toBeTrue();
    });
});

it('uses the configured root model owner columns in related scope queries', function (): void {
    config()->set([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliate-network.models.site' => NetworkOwnerScopeCustomColumnsSite::class,
    ]);

    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function (): void {
        $sql = AffiliateOffer::query()->toSql();

        expect($sql)->toContain('host_owner_type', 'host_owner_id');
    });
});
