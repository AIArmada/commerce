<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Dashboard\EntryPoints\Filament\Pages;

use AIArmada\AffiliateNetwork\Data\ApplicationStatus;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\OfferStatus;
use AIArmada\AffiliateNetwork\Data\SettlementStatus;
use AIArmada\AffiliateNetwork\Data\SiteStatus;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\EnrollmentApi;
use AIArmada\AffiliateNetwork\Features\Enrollment\Api\RecentApplication;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferApplication;
use AIArmada\AffiliateNetwork\Features\Ledger\Api\MerchantReceivables;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\MerchantStatement;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Collection;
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

    /** @var Collection<int, AffiliateOffer>|null */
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
     * @return Collection<int, AffiliateOffer>
     */
    public function getTopOffers(): Collection
    {
        return $this->memoizedTopOffers ??= AffiliateOffer::query()
            ->with('site')
            ->where('status', OfferStatus::Published)
            ->withCount('applications')
            ->orderByDesc('applications_count')
            ->limit(5)
            ->get();
    }

    /** @return array<string, array{unbilled_minor: int, outstanding_minor: int, available_credit_minor: int, issued_fee_minor: int, issued_creator_share_minor: int}> */
    public function getReceivableTotals(): array
    {
        $receivables = app(MerchantReceivables::class)->execute();
        $totals = [];

        foreach ($receivables['unbilled'] as $row) {
            $currency = $row['currency'];
            $totals[$currency] ??= ['unbilled_minor' => 0, 'outstanding_minor' => 0, 'available_credit_minor' => 0, 'issued_fee_minor' => 0, 'issued_creator_share_minor' => 0];
            $totals[$currency]['unbilled_minor'] += $row['commission_minor'];
        }

        foreach ($receivables['outstanding'] as $row) {
            $currency = $row['currency'];
            $totals[$currency] ??= ['unbilled_minor' => 0, 'outstanding_minor' => 0, 'available_credit_minor' => 0, 'issued_fee_minor' => 0, 'issued_creator_share_minor' => 0];
            $totals[$currency]['outstanding_minor'] += $row['outstanding_minor'];
            $totals[$currency]['available_credit_minor'] += $row['available_credit_minor'];
            $totals[$currency]['issued_fee_minor'] += $row['fee_minor'];
            $totals[$currency]['issued_creator_share_minor'] += $row['payout_minor'];
        }

        ksort($totals);

        return $totals;
    }

    public function getSitesCount(): int
    {
        return $this->memoizedCounts['sites'] ??= AffiliateSite::query()->count();
    }

    public function getVerifiedSitesCount(): int
    {
        return $this->memoizedCounts['verified_sites'] ??= AffiliateSite::query()
            ->where('status', SiteStatus::Verified)
            ->count();
    }

    public function getActiveOffersCount(): int
    {
        return $this->memoizedCounts['active_offers'] ??= AffiliateOffer::query()
            ->where('status', OfferStatus::Published)
            ->count();
    }

    public function getPendingApplicationsCount(): int
    {
        return $this->memoizedCounts['pending_applications'] ??= AffiliateOfferApplication::query()
            ->where('status', ApplicationStatus::Pending)
            ->count();
    }

    public function getPendingLegsCount(): int
    {
        return $this->memoizedCounts['pending_legs'] ??= OwnerScopeOverride::withoutIncludeGlobal(fn (): int => NetworkConversionLeg::query()
            ->withoutOwnerScope()
            ->whereHas('site')
            ->where('status', LegStatus::Pending)
            ->whereNull('parent_leg_id')
            ->count());
    }

    public function getOpenStatementsCount(): int
    {
        return $this->memoizedCounts['open_statements'] ??= MerchantStatement::query()->forOwner()
            ->where('status', SettlementStatus::Issued)
            ->count();
    }
}
