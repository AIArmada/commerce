<?php

declare(strict_types=1);

namespace AIArmada\Affiliates;

use AIArmada\Affiliates\Cart\AffiliateDiscountConditionProvider;
use AIArmada\Affiliates\Contracts\AffiliateWebhookTransport;
use AIArmada\Affiliates\Contracts\CreativeAssetFilesystem;
use AIArmada\Affiliates\Contracts\CreativeAssetRemoval;
use AIArmada\Affiliates\Contracts\CreativeAssetReplacement;
use AIArmada\Affiliates\Contracts\NetworkPostbackGateway;
use AIArmada\Affiliates\Contracts\PayoutCsvWriter;
use AIArmada\Affiliates\Contracts\PayoutProcessorRegistry;
use AIArmada\Affiliates\Contracts\TaxRecipientProvider;
use AIArmada\Affiliates\Contracts\TaxWorksheetWriter;
use AIArmada\Affiliates\Drivers\Exports\LocalPayoutCsvWriter;
use AIArmada\Affiliates\Drivers\Media\SpatieCreativeAssetFilesystem;
use AIArmada\Affiliates\Drivers\Media\SpatieCreativeAssetRemoval;
use AIArmada\Affiliates\Drivers\Media\SpatieCreativeAssetReplacement;
use AIArmada\Affiliates\Drivers\Network\HttpNetworkPostbackGateway;
use AIArmada\Affiliates\Drivers\Payouts\PayoutProcessorFactory;
use AIArmada\Affiliates\Drivers\Tax\SpatieTaxWorksheetWriter;
use AIArmada\Affiliates\Drivers\Tax\UnavailableTaxRecipientProvider;
use AIArmada\Affiliates\Drivers\Webhooks\PinnedAffiliateWebhookTransport;
use AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionRegistration;
use AIArmada\Affiliates\Platform\ExtensionRegistry;
use AIArmada\Affiliates\Platform\FeatureCatalog;
use AIArmada\Affiliates\Platform\FeatureModule;
use AIArmada\Affiliates\Support\Integrations\CartBridge;
use AIArmada\Cart\Conditions\ConditionProviderRegistry;
use AIArmada\Cart\Runtime\CartManagerInterface;
use AIArmada\CommerceSupport\Support\SettingsMigrationPath;
use AIArmada\Orders\Events\CommissionAttributionRequired;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Blade;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

final class AffiliatesServiceProvider extends PackageServiceProvider
{
    /** @var array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<string>>}|null */
    private ?array $catalog = null;

    public function configurePackage(Package $package): void
    {
        $package
            ->name('affiliates')
            ->hasConfigFile('affiliates')
            ->hasViews('affiliates')
            ->runsMigrations()
            ->discoversMigrations();
    }

    public function packageRegistered(): void
    {
        $catalog = $this->catalog();

        $this->app->bindIf(CreativeAssetFilesystem::class, SpatieCreativeAssetFilesystem::class);
        $this->app->bindIf(CreativeAssetRemoval::class, SpatieCreativeAssetRemoval::class);
        $this->app->bindIf(CreativeAssetReplacement::class, SpatieCreativeAssetReplacement::class);
        $this->app->bindIf(PayoutCsvWriter::class, LocalPayoutCsvWriter::class);
        $this->app->bindIf(NetworkPostbackGateway::class, HttpNetworkPostbackGateway::class);
        $this->app->bindIf(TaxRecipientProvider::class, UnavailableTaxRecipientProvider::class);
        $this->app->bindIf(TaxWorksheetWriter::class, SpatieTaxWorksheetWriter::class);
        $this->app->bindIf(AffiliateWebhookTransport::class, PinnedAffiliateWebhookTransport::class);

        $this->app->singleton(ExtensionRegistry::class, fn (Application $app): ExtensionRegistry => new ExtensionRegistry($app, $catalog['extensions']));

        foreach (array_keys($catalog['features']) as $name) {
            $module = $this->app->make($this->moduleClass($name));

            if ($module instanceof FeatureModule) {
                $module->register($this->app);
            }
        }

        $this->app->singleton(PayoutProcessorRegistry::class, PayoutProcessorFactory::class);
        $this->app->singleton(Support\Catalog\PromotableRegistry::class);
        $this->app->singleton(CartBridge::class);

        $this->app->singleton(AffiliateDiscountConditionProvider::class);

        $this->registerSettingsMigrationPath();
    }

    private function registerSettingsMigrationPath(): void
    {
        SettingsMigrationPath::register($this->app, __DIR__ . '/../database/settings');
    }

    public function packageBooted(): void
    {
        foreach (array_keys($this->catalog()['features']) as $name) {
            $module = $this->app->make($this->moduleClass($name));

            if ($module instanceof FeatureModule) {
                $module->boot($this->app);
            }
        }

        $this->loadRoutesFrom(__DIR__ . '/Features/Identity/Routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/Features/Programs/Routes/api.php');

        Blade::anonymousComponentNamespace('affiliates::components', 'affiliates');

        if (
            config('affiliates.features.cart_integration.enabled', true)
            && class_exists(ConditionProviderRegistry::class)
        ) {
            $this->app->make(ConditionProviderRegistry::class)
                ->register(AffiliateDiscountConditionProvider::class);
        }

        if (
            config('affiliates.features.commission_tracking.enabled', true)
            && class_exists(CommissionAttributionRequired::class)
            && interface_exists(CartManagerInterface::class)
            && ! $this->networkCoordinatesAttribution()
        ) {
            $this->app->make(OrderCommissionRegistration::class)->register();
        }

    }

    private function networkCoordinatesAttribution(): bool
    {
        $providers = $this->app->getLoadedProviders();

        return isset($providers['AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider'])
            && config('affiliate-network.checkout.enabled', false)
            && config('affiliate-network.checkout.listen_for_orders', true);
    }

    private function moduleClass(string $feature): string
    {
        return __NAMESPACE__ . '\\Features\\' . $feature . '\\FeatureModule';
    }

    /** @return array{features: array<string, string>, owners: array<string, string>, writes: array<string, list<string>>, extensions: array<string, list<string>>} */
    private function catalog(): array
    {
        return $this->catalog ??= FeatureCatalog::load(dirname(__DIR__), __NAMESPACE__);
    }
}
