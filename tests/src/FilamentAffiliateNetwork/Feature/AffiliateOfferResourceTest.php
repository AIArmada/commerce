<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\CommercialAgreementAuthorizer;
use AIArmada\AffiliateNetwork\Data\AgreementStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\ProposeOfferAgreement;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferCategoryResource;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\Pages\EditAffiliateOffer;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers\AgreementsRelationManager;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource\RelationManagers\LinksRelationManager;
use AIArmada\FilamentAffiliateNetwork\Features\Enrollment\EntryPoints\Filament\Resources\AffiliateOfferApplicationResource;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource\RelationManagers\StatementsRelationManager;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;

test('exposes affiliate network catalog, enrollment and site resource routes and relations', function (): void {
    expect(AffiliateOfferCategoryResource::getPages())->toHaveKeys(['index', 'create', 'edit'])
        ->and(AffiliateOfferResource::getPages())->toHaveKeys(['index', 'create', 'edit'])
        ->and(AffiliateOfferResource::getRelations())->toContain(LinksRelationManager::class)
        ->and(AffiliateOfferApplicationResource::getPages())->toHaveKeys(['index', 'view'])
        ->and(AffiliateOfferApplicationResource::getRelations())->toBe([])
        ->and(AffiliateSiteResource::getPages())->toHaveKeys(['index', 'create', 'edit'])
        ->and(AffiliateSiteResource::getRelations())->toBe([StatementsRelationManager::class]);
});

test('an administrator cannot accept their own commercial agreement by changing actor roles', function (): void {
    Gate::define('affiliate-network.admin', fn (): bool => true);
    $user = User::factory()->create();
    $this->actingAs($user);
    $actor = 'admin:' . $user->getKey();
    $authorizer = Mockery::mock(CommercialAgreementAuthorizer::class);
    $authorizer->shouldReceive('assertCanPropose')->andReturnNull();
    $authorizer->shouldReceive('assertCanAccept')->andReturnNull();
    app()->instance(CommercialAgreementAuthorizer::class, $authorizer);
    $site = AffiliateSite::factory()->verified()->create();
    $offer = AffiliateOffer::factory()->published()->forSite($site)->create();
    $agreement = app(ProposeOfferAgreement::class)->execute($offer->id, (string) Str::uuid(), [], actorReference: $actor);

    Livewire::test(AgreementsRelationManager::class, [
        'ownerRecord' => $offer,
        'pageClass' => EditAffiliateOffer::class,
    ])->callAction(TestAction::make('accept')->table($agreement))->assertForbidden();

    expect($agreement->fresh()->status)->toBe(AgreementStatus::Proposed)
        ->and($agreement->fresh()->accepted_by)->toBeNull();
});
