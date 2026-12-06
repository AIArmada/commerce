<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Isolated;

use AIArmada\Addressing\AddressingServiceProvider;
use AIArmada\CommerceSupport\SupportServiceProvider;
use AIArmada\Communications\CommunicationsServiceProvider;
use AIArmada\Contacting\ContactingServiceProvider;
use AIArmada\Events\Contracts\EventCartDriver;
use AIArmada\Events\Contracts\EventCheckInService;
use AIArmada\Events\Contracts\EventCheckoutIntentResolver;
use AIArmada\Events\Contracts\EventOrderDriver;
use AIArmada\Events\Contracts\EventOrderItemFulfillmentResolver;
use AIArmada\Events\Contracts\EventPassIssuanceService;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\EventsServiceProvider;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\OccurrenceStatus;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionService;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\RegistrationStatus;
use AIArmada\Events\Platform\CommerceIntegration;
use AIArmada\Events\Platform\LifecyclePolicy;
use AIArmada\Inventory\InventoryServiceProvider;
use AIArmada\Seating\SeatingServiceProvider;
use AIArmada\Ticketing\TicketingServiceProvider;
use Composer\InstalledVersions;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase;
use RuntimeException;

final class EventsWithoutCommerceTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            LivewireServiceProvider::class,
            SupportServiceProvider::class,
            AddressingServiceProvider::class,
            CommunicationsServiceProvider::class,
            ContactingServiceProvider::class,
            InventoryServiceProvider::class,
            SeatingServiceProvider::class,
            TicketingServiceProvider::class,
            EventsServiceProvider::class,
        ];
    }

    public function test_optional_commerce_packages_are_not_installed(): void
    {
        foreach (['orders', 'cart', 'checkout', 'affiliates'] as $package) {
            self::assertFalse(InstalledVersions::isInstalled('aiarmada/' . $package));
        }

        self::assertFalse(class_exists('AIArmada\\Orders\\Models\\Order'));
        self::assertFalse(class_exists('AIArmada\\Cart\\Cart'));
        self::assertFalse(interface_exists('AIArmada\\Checkout\\Runtime\\CheckoutServiceInterface'));
        self::assertFalse(class_exists('AIArmada\\Affiliates\\Features\\Identity\\Models\\Affiliate'));
        self::assertFalse(CommerceIntegration::aiArmadaOrderFulfillmentAvailable());
        self::assertFalse(CommerceIntegration::aiArmadaCheckoutAvailable());
        self::assertFalse($this->app->bound(OfflineAdmissionService::class));
        self::assertFalse($this->app->bound(EventCheckoutIntentResolver::class));
        self::assertFalse($this->app->bound(EventOrderItemFulfillmentResolver::class));
    }

    public function test_event_states_are_available_without_filament(): void
    {
        self::assertFalse(InstalledVersions::isInstalled('filament/support'));
        self::assertFalse(interface_exists('Filament\\Support\\Contracts\\HasColor'));
        self::assertArrayHasKey('published', OccurrenceStatus::options());
        self::assertArrayHasKey('confirmed', RegistrationStatus::options());
        self::assertInstanceOf(\Spatie\ModelStates\StateConfig::class, OccurrenceStatus::config());
        self::assertInstanceOf(\Spatie\ModelStates\StateConfig::class, RegistrationStatus::config());
    }

    public function test_core_event_services_resolve_without_optional_commerce(): void
    {
        self::assertInstanceOf(CatalogApi::class, $this->app->make(CatalogApi::class));
        self::assertInstanceOf(RegistrationsApi::class, $this->app->make(RegistrationsApi::class));
        self::assertInstanceOf(RegistrationServiceInterface::class, $this->app->make(RegistrationServiceInterface::class));
        self::assertInstanceOf(EventCheckInService::class, $this->app->make(EventCheckInService::class));
        self::assertInstanceOf(EventPassIssuanceService::class, $this->app->make(EventPassIssuanceService::class));

        $policy = $this->app->make(LifecyclePolicy::class);

        self::assertTrue($policy->canIssuePasses('confirmed'));
        self::assertFalse($policy->canIssuePasses('cancelled'));
    }

    public function test_unavailable_cart_integration_fails_explicitly(): void
    {
        $driver = $this->app->make(EventCartDriver::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The AIArmada cart integration is unavailable.');

        $driver->currentCartId();
    }

    public function test_unavailable_order_integration_fails_explicitly(): void
    {
        $driver = $this->app->make(EventOrderDriver::class);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The AIArmada order item fulfillment integration is unavailable.');

        $driver->markItemFulfillment('unavailable');
    }
}
