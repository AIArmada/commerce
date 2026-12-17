<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Data\SiteStatus;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliateNetwork\Features\Catalog\EntryPoints\Filament\Resources\AffiliateOfferResource;
use AIArmada\FilamentAffiliateNetwork\Features\Dashboard\EntryPoints\Filament\Pages\MerchantDashboardPage;
use AIArmada\FilamentAffiliateNetwork\Features\Dashboard\EntryPoints\Filament\Widgets\NetworkStatsWidget;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Actions\SyncSiteCatalog;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource;
use AIArmada\FilamentAffiliateNetwork\Features\Sites\EntryPoints\Filament\Resources\AffiliateSiteResource\Pages\ListAffiliateSites;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    Gate::define('affiliate-network.admin', fn (User $user): bool => $user->email === 'admin@example.com');
});

it('denies network-wide surfaces without the configured admin ability', function (): void {
    expect(NetworkAdminAccess::allows())->toBeFalse()
        ->and(AffiliateSiteResource::canViewAny())->toBeFalse()
        ->and(MerchantDashboardPage::canAccess())->toBeFalse()
        ->and(NetworkStatsWidget::canView())->toBeFalse();
});

it('allows network-wide surfaces only for an admin user', function (): void {
    $admin = User::factory()->create(['email' => 'admin@example.com']);
    $regularUser = User::factory()->create(['email' => 'regular@example.com']);

    expect(NetworkAdminAccess::allows($admin))->toBeTrue()
        ->and(NetworkAdminAccess::allows($regularUser))->toBeFalse();

    $this->actingAs($admin);

    expect(AffiliateOfferResource::canViewAny())->toBeTrue()
        ->and(MerchantDashboardPage::canAccess())->toBeTrue()
        ->and(NetworkStatsWidget::canView())->toBeTrue();
});

it('denies a direct catalog synchronization action without network admin authorization', function (): void {
    $this->actingAs(User::factory()->create(['email' => 'regular@example.com']));
    $action = SyncSiteCatalog::make();
    $site = AffiliateSite::factory()->verified()->create();

    expect(fn () => ($action->getActionFunction())($site))->toThrow(HttpException::class);
});

it('denies a mounted site action after network admin authorization is revoked', function (): void {
    $admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->actingAs($admin);
    $site = AffiliateSite::factory()->verified()->create();
    $component = Livewire::test(ListAffiliateSites::class);

    Gate::define('affiliate-network.admin', fn (): bool => false);

    $component->callAction(TestAction::make('suspend')->table($site))->assertForbidden();

    expect($site->fresh()->status)->toBe(SiteStatus::Verified);
});
