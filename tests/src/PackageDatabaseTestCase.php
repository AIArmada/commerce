<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests;

use AIArmada\Addressing\AddressingServiceProvider;
use AIArmada\AffiliateNetwork\AffiliateNetworkServiceProvider;
use AIArmada\Affiliates\AffiliatesServiceProvider;
use AIArmada\Cart\CartServiceProvider;
use AIArmada\Checkout\CheckoutServiceProvider;
use AIArmada\Chip\ChipServiceProvider;
use AIArmada\Communications\CommunicationsServiceProvider;
use AIArmada\Contacting\ContactingServiceProvider;
use AIArmada\Customers\CustomersServiceProvider;
use AIArmada\Docs\DocsServiceProvider;
use AIArmada\Engagement\EngagementServiceProvider;
use AIArmada\Events\EventsServiceProvider;
use AIArmada\Growth\GrowthServiceProvider;
use AIArmada\Jnt\JntServiceProvider;
use AIArmada\Links\LinksServiceProvider;
use AIArmada\Moderation\ModerationServiceProvider;
use AIArmada\Products\ProductsServiceProvider;
use AIArmada\References\ReferencesServiceProvider;
use AIArmada\Rewards\RewardsServiceProvider;
use AIArmada\Seating\SeatingServiceProvider;
use AIArmada\Shipping\ShippingServiceProvider;
use AIArmada\Signals\SignalsServiceProvider;
use AIArmada\Ticketing\TicketingServiceProvider;
use AIArmada\Vouchers\VoucherServiceProvider;
use Livewire\LivewireServiceProvider;

abstract class PackageDatabaseTestCase extends TestCase
{
    protected const array PACKAGES = [];

    private const array PACKAGE_PROVIDERS = [
        AddressingServiceProvider::class => 'addressing',
        AffiliateNetworkServiceProvider::class => 'affiliate-network',
        AffiliatesServiceProvider::class => 'affiliates',
        CartServiceProvider::class => 'cart',
        CheckoutServiceProvider::class => 'checkout',
        ChipServiceProvider::class => 'chip',
        CommunicationsServiceProvider::class => 'communications',
        ContactingServiceProvider::class => 'contacting',
        CustomersServiceProvider::class => 'customers',
        DocsServiceProvider::class => 'docs',
        EngagementServiceProvider::class => 'engagement',
        EventsServiceProvider::class => 'events',
        GrowthServiceProvider::class => 'growth',
        JntServiceProvider::class => 'jnt',
        LinksServiceProvider::class => 'links',
        ModerationServiceProvider::class => 'moderation',
        ProductsServiceProvider::class => 'products',
        ReferencesServiceProvider::class => 'references',
        RewardsServiceProvider::class => 'rewards',
        SeatingServiceProvider::class => 'seating',
        ShippingServiceProvider::class => 'shipping',
        SignalsServiceProvider::class => 'signals',
        TicketingServiceProvider::class => 'ticketing',
        VoucherServiceProvider::class => 'vouchers',
    ];

    protected function getPackageProviders($app): array
    {
        return array_values(array_filter(parent::getPackageProviders($app), static function (string $provider): bool {
            if ($provider === LivewireServiceProvider::class) {
                return in_array('seating', static::PACKAGES, true) || in_array('communications', static::PACKAGES, true);
            }

            return ! isset(self::PACKAGE_PROVIDERS[$provider]) || in_array(self::PACKAGE_PROVIDERS[$provider], static::PACKAGES, true);
        }));
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations/commerce-support');

        foreach (static::PACKAGES as $package) {
            $this->loadMigrationsFrom(__DIR__ . '/../../packages/' . $package . '/database/migrations');
        }

        $this->defineFixtureMigrations();
    }

    protected function registerOrdersFeatures(): void
    {
        if (in_array('orders', static::PACKAGES, true)) {
            parent::registerOrdersFeatures();
        }
    }
}
