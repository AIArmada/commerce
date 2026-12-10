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

it('honors disabled owner scoping for related reads and writes', function (): void {
    config()->set([
        'affiliate-network.owner.enabled' => false,
        'affiliate-network.owner.include_global' => false,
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

it('uses the configured root owner columns for reads and writes', function (): void {
    config()->set([
        'affiliate-network.owner.enabled' => true,
        'affiliate-network.owner.include_global' => false,
        'affiliate-network.owner.owner_type_column' => 'host_owner_type',
        'affiliate-network.owner.owner_id_column' => 'host_owner_id',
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
