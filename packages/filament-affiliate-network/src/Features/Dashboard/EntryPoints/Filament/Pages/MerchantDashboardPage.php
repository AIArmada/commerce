<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Dashboard\EntryPoints\Filament\Pages;

use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Api\CatalogApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\RecentApplication;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\LedgerApi;
use AIArmada\AffiliateNetwork\Features\Sites\Api\SitesApi;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use UnitEnum;

final class MerchantDashboardPage extends Page
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Merchant Dashboard';

    protected static ?string $title = 'Merchant Dashboard';

    protected static ?string $slug = 'affiliate-network/merchant-dashboard';

    protected string $view = 'filament-affiliate-network::pages.merchant-dashboard';

    /** @var SupportCollection<int, RecentApplication>|null */
    private ?SupportCollection $memoizedRecentApplications = null;

    /** @var Collection<int, Model>|null */
    private ?Collection $memoizedTopOffers = null;

    /** @var array<string, int> */
    private array $memoizedCounts = [];

    public static function canAccess(): bool
    {
        return parent::canAccess() && NetworkAdminAccess::allows();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliate-network.navigation.group');
    }

    public static function getNavigationSort(): int
    {
        return config('filament-affiliate-network.navigation.sort', 50) - 1;
    }

    public function getTitle(): string
    {
        return 'Merchant Dashboard';
    }

    protected function getHeaderWidgets(): array
    {
        return [];
    }

    /**
     * @return array<int, Stat>
     */
    public function getStats(): array
    {
        return [
            Stat::make('Sites', number_format($this->getSitesCount()))
                ->icon('heroicon-o-globe-alt')
                ->description('Total sites'),
            Stat::make('Verified Sites', number_format($this->getVerifiedSitesCount()))
                ->icon('heroicon-o-check-badge')
                ->description('Ready for affiliate traffic'),
            Stat::make('Active Offers', number_format($this->getActiveOffersCount()))
                ->icon('heroicon-o-gift')
                ->description('Currently running offers'),
            Stat::make('Pending Applications', number_format($this->getPendingApplicationsCount()))
                ->icon('heroicon-o-clock')
                ->description('Awaiting review'),
            Stat::make('Pending Lock Legs', number_format($this->getPendingLegsCount()))
                ->icon('heroicon-o-lock-closed')
                ->description('Awaiting lock maturity'),
            Stat::make('Issued Statements', number_format($this->getOpenStatementsCount()))
                ->icon('heroicon-o-document-currency-dollar')
                ->description('Issued but unpaid'),
        ];
    }

    /**
     * @return SupportCollection<int, RecentApplication>
     */
    public function getRecentApplications(): SupportCollection
    {
        return $this->memoizedRecentApplications ??= collect(app(EnrollmentApi::class)->recentPendingApplications());
    }

    /**
     * @return Collection<int, Model>
     */
    public function getTopOffers(): Collection
    {
        if ($this->memoizedTopOffers instanceof Collection) {
            return $this->memoizedTopOffers;
        }

        /** @var class-string<Model> $model */
        $model = ModelClassGuard::assertModelClass(app(CatalogApi::class)->offerModelClass());

        return $this->memoizedTopOffers = $model::query()
            ->with('site')
            ->where('status', OfferStatus::Published)
            ->withCount('applications')
            ->orderByDesc('applications_count')
            ->limit(5)
            ->get();
    }

    public function getSitesCount(): int
    {
        return $this->memoizedCounts['sites'] ??= app(SitesApi::class)->countSites();
    }

    public function getVerifiedSitesCount(): int
    {
        return $this->memoizedCounts['verified_sites'] ??= app(SitesApi::class)->countVerifiedSites();
    }

    public function getActiveOffersCount(): int
    {
        return $this->memoizedCounts['active_offers'] ??= app(CatalogApi::class)->countPublishedOffers();
    }

    public function getPendingApplicationsCount(): int
    {
        return $this->memoizedCounts['pending_applications'] ??= app(EnrollmentApi::class)->countPendingApplications();
    }

    public function getPendingLegsCount(): int
    {
        return $this->memoizedCounts['pending_legs'] ??= app(LedgerApi::class)->countPendingLegs();
    }

    public function getOpenStatementsCount(): int
    {
        return $this->memoizedCounts['open_statements'] ??= app(LedgerApi::class)->countIssuedStatements();
    }
}
