<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests;

use AIArmada\Filament\Communications\FilamentCommunicationsServiceProvider;
use AIArmada\FilamentAddressing\FilamentAddressingServiceProvider;
use AIArmada\FilamentAffiliateNetwork\FilamentAffiliateNetworkServiceProvider;
use AIArmada\FilamentAffiliates\FilamentAffiliatesServiceProvider;
use AIArmada\FilamentAuthz\FilamentAuthzServiceProvider;
use AIArmada\FilamentCart\FilamentCartServiceProvider;
use AIArmada\FilamentCashier\FilamentCashierServiceProvider;
use AIArmada\FilamentChip\FilamentChipServiceProvider;
use AIArmada\FilamentContacting\FilamentContactingServiceProvider;
use AIArmada\FilamentDocs\FilamentDocsServiceProvider;
use AIArmada\FilamentEngagement\FilamentEngagementServiceProvider;
use AIArmada\FilamentEvents\FilamentEventsServiceProvider;
use AIArmada\FilamentGrowth\FilamentGrowthServiceProvider;
use AIArmada\FilamentLinks\FilamentLinksServiceProvider;
use AIArmada\FilamentReferences\FilamentReferencesServiceProvider;
use AIArmada\FilamentRewards\FilamentRewardsServiceProvider;
use AIArmada\FilamentSeating\FilamentSeatingServiceProvider;
use AIArmada\FilamentShipping\FilamentShippingServiceProvider;
use AIArmada\FilamentSignals\FilamentSignalsServiceProvider;
use AIArmada\FilamentTicketing\FilamentTicketingServiceProvider;
use AIArmada\FilamentVouchers\FilamentVouchersServiceProvider;
use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Filament\Actions\ActionsServiceProvider;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider as FilamentSupportServiceProvider;
use Filament\Tables\TablesServiceProvider;

abstract class FilamentTestCase extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), ...self::presentationProviders()];
    }

    public static function presentationProviders(): array
    {
        return [
            BladeIconsServiceProvider::class,
            BladeHeroiconsServiceProvider::class,
            LivewireTestingServiceProvider::class,
            FilamentSupportServiceProvider::class,
            ActionsServiceProvider::class,
            SchemasServiceProvider::class,
            FormsServiceProvider::class,
            TablesServiceProvider::class,
            FilamentServiceProvider::class,
            NotificationsServiceProvider::class,
            FilamentEngagementServiceProvider::class,
            FilamentEventsServiceProvider::class,
            FilamentDocsServiceProvider::class,
            FilamentSignalsServiceProvider::class,
            FilamentGrowthServiceProvider::class,
            FilamentContactingServiceProvider::class,
            FilamentCartServiceProvider::class,
            FilamentChipServiceProvider::class,
            FilamentAuthzServiceProvider::class,
            FilamentRewardsServiceProvider::class,
            FilamentVouchersServiceProvider::class,
            FilamentAffiliatesServiceProvider::class,
            FilamentAffiliateNetworkServiceProvider::class,
            FilamentAddressingServiceProvider::class,
            FilamentCommunicationsServiceProvider::class,
            FilamentReferencesServiceProvider::class,
            FilamentLinksServiceProvider::class,
            FilamentShippingServiceProvider::class,
            FilamentCashierServiceProvider::class,
            FilamentSeatingServiceProvider::class,
            FilamentTicketingServiceProvider::class,
            TestPanelProvider::class,
        ];
    }
}
