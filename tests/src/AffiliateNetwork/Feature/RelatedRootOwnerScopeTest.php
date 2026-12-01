<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

it('uses the configured root model owner columns for reads and writes', function (): void {
    config()->set([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliate-network.models.site' => NetworkOwnerScopeCustomColumnsSite::class,
    ]);

    $owner = User::factory()->create();
    $other = User::factory()->create();
    $table = (new AffiliateSite)->getTable();

    Schema::table($table, function (Blueprint $table): void {
        $table->string('host_owner_type')->nullable();
        $table->uuid('host_owner_id')->nullable();
    });

    $site = OwnerContext::withOwner($owner, fn (): AffiliateSite => AffiliateSite::factory()->verified()->forOwner($owner)->create());

    DB::table($table)->where('id', $site->getKey())->update([
        'host_owner_type' => $owner->getMorphClass(),
        'host_owner_id' => $owner->getKey(),
    ]);

    $offer = OwnerContext::withOwner($owner, function () use ($site, $owner): AffiliateOffer {
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create();

        expect(AffiliateOffer::query()->whereKey($offer->getKey())->exists())->toBeTrue();

        $record = app(SitesApi::class)->findById((string) $site->getKey());

        expect($record?->ownerType)->toBe($owner->getMorphClass())
            ->and($record?->ownerId)->toBe($owner->getKey());

        return $offer;
    });

    OwnerContext::withOwner($other, function () use ($site, $offer): void {
        expect(AffiliateOffer::query()->whereKey($offer->getKey())->exists())->toBeFalse()
            ->and(fn () => AffiliateOffer::factory()->published()->forSite($site)->create())->toThrow(RuntimeException::class)
            ->and(fn () => $offer->delete())->toThrow(RuntimeException::class);
    });
});
