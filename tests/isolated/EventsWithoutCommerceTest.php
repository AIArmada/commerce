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
use AIArmada\Events\Contracts\EventTicketingDriver;
use AIArmada\Events\Contracts\RegistrationServiceInterface;
use AIArmada\Events\Data\EventOrderData;
use AIArmada\Events\Data\EventOrderItemData;
use AIArmada\Events\Data\EventRefundMatchData;
use AIArmada\Events\Data\EventRefundResultData;
use AIArmada\Events\Data\EventRefundStateData;
use AIArmada\Events\EventsServiceProvider;
use AIArmada\Events\Features\Catalog\Api\CatalogApi;
use AIArmada\Events\Features\Catalog\States\OccurrenceStatus\OccurrenceStatus;
use AIArmada\Events\Features\Commerce\Actions\RestoreTicketInventoryOnRegistrationRefundedAction;
use AIArmada\Events\Features\Commerce\Api\OfflineAdmissionService;
use AIArmada\Events\Features\Registrations\Api\RegistrationsApi;
use AIArmada\Events\Features\Registrations\Api\RegistrationSummary;
use AIArmada\Events\Features\Registrations\States\RegistrationStatus\RegistrationStatus;
use AIArmada\Events\Platform\CommerceIntegration;
use AIArmada\Events\Platform\LifecyclePolicy;
use AIArmada\Inventory\InventoryServiceProvider;
use AIArmada\Seating\SeatingServiceProvider;
use AIArmada\Ticketing\TicketingServiceProvider;
use Composer\InstalledVersions;
use Illuminate\Support\Facades\DB;
use Livewire\LivewireServiceProvider;
use Mockery;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use Spatie\ModelStates\StateConfig;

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
        self::assertInstanceOf(StateConfig::class, OccurrenceStatus::config());
        self::assertInstanceOf(StateConfig::class, RegistrationStatus::config());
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

    public function test_nullable_order_lookups_degrade_gracefully_without_orders(): void
    {
        $driver = $this->app->make(EventOrderDriver::class);

        self::assertNull($driver->orderNumber('external-order-1'));
        self::assertNull($driver->orderSnapshot('external-order-1'));
        self::assertNull($driver->orderItemSnapshot('external-item-1'));
        self::assertNull($driver->refundState('external-refund-1'));
        self::assertNull($driver->refundIdForRegistration('external-order-1', 'registration-1'));

        $match = $driver->matchProviderRefundConfirmation(
            provider: 'stripe',
            providerRefundId: 're_1',
            relatedPaymentId: 'pay_1',
            amount: 5000,
            currency: 'MYR',
            eventRegistrationId: 'registration-1',
        );

        self::assertSame(0, $match->matchedCount);
        self::assertNull($match->refundId);
        self::assertFalse($match->pending);
    }

    public function test_order_mutations_fail_explicitly_without_orders(): void
    {
        $driver = $this->app->make(EventOrderDriver::class);

        $mutations = [
            'isPaidOrder' => fn () => $driver->isPaidOrder('external-order-1'),
            'assertOrderVisible' => fn () => $driver->assertOrderVisible('external-order-1'),
            'createRefund' => fn () => $driver->createRefund('external-order-1', 100, 'reason'),
            'claimRefund' => fn () => $driver->claimRefund('external-refund-1'),
            'completeRefund' => fn () => $driver->completeRefund('external-refund-1'),
            'failRefund' => fn () => $driver->failRefund('external-refund-1', 'reason'),
            'submitRefund' => fn () => $driver->submitRefund('external-refund-1'),
            'correlateRefundProviderReference' => fn () => $driver->correlateRefundProviderReference('external-refund-1', null, null),
        ];

        foreach ($mutations as $method => $mutation) {
            try {
                $mutation();
                self::fail($method . ' did not fail without the orders integration.');
            } catch (RuntimeException $exception) {
                self::assertSame('The AIArmada orders integration is unavailable.', $exception->getMessage(), $method);
            }
        }
    }

    public function test_registration_refund_inventory_restore_degrades_without_orders(): void
    {
        $registrations = Mockery::mock(RegistrationsApi::class);
        $registrations->shouldReceive('summarize')->once()->with('registration-1')->andReturn(new RegistrationSummary(
            id: 'registration-1',
            registrationNo: 'REG-1',
            eventId: 'event-1',
            occurrenceId: null,
            sessionId: null,
            status: 'confirmed',
            registrantType: null,
            registrantId: null,
            totalAmount: 5000,
            currency: 'MYR',
            paymentStatus: 'paid',
            isBundleRoot: true,
            parentRegistrationId: null,
            externalOrderId: 'external-order-1',
            externalOrderType: null,
        ));
        $registrations->shouldReceive('lock')->once()->with('registration-1');

        $ticketing = Mockery::mock(EventTicketingDriver::class);
        $ticketing->shouldNotReceive('restoreRefundedRegistrationItemInventory');

        $action = new RestoreTicketInventoryOnRegistrationRefundedAction(
            registrations: $registrations,
            orders: $this->app->make(EventOrderDriver::class),
            ticketing: $ticketing,
        );

        $action->handle('registration-1');

        self::assertSame(0, DB::transactionLevel());
    }

    public function test_host_custom_order_driver_is_preserved_without_orders(): void
    {
        $custom = new class implements EventOrderDriver
        {
            public function isPaidOrder(string $orderId): bool
            {
                return false;
            }

            public function orderNumber(string $orderId): ?string
            {
                return 'CUSTOM-' . $orderId;
            }

            public function orderSnapshot(string $orderId): ?EventOrderData
            {
                return null;
            }

            public function orderItemSnapshot(string $orderItemId): ?EventOrderItemData
            {
                return null;
            }

            public function assertOrderVisible(string $orderId): void {}

            public function refundState(string $refundId): ?EventRefundStateData
            {
                return null;
            }

            public function markItemFulfillment(string $orderItemId): ?array
            {
                return null;
            }

            public function restoreItemOptions(string $orderItemId, ?array $options): void {}

            public function createRefund(string $orderId, int $amount, string $reason, ?string $transactionId = null, array $metadata = []): string
            {
                return 'custom-refund';
            }

            public function refundIdForRegistration(string $orderId, string $registrationId): ?string
            {
                return null;
            }

            public function claimRefund(string $refundId): bool
            {
                return false;
            }

            public function completeRefund(string $refundId, ?string $transactionId = null): void {}

            public function failRefund(string $refundId, string $reason): void {}

            public function submitRefund(string $refundId): EventRefundResultData
            {
                return new EventRefundResultData(status: 'pending');
            }

            public function matchProviderRefundConfirmation(string $provider, ?string $providerRefundId, ?string $relatedPaymentId, int $amount, string $currency, ?string $eventRegistrationId): EventRefundMatchData
            {
                return new EventRefundMatchData(refundId: null, matchedCount: 0, pending: false, ownerType: null, ownerId: null);
            }

            public function correlateRefundProviderReference(string $refundId, ?string $providerRefundId, ?string $relatedPaymentId): bool
            {
                return false;
            }
        };

        $this->app->bind(EventOrderDriver::class, fn (): EventOrderDriver => $custom);

        self::assertSame($custom, $this->app->make(EventOrderDriver::class));
        self::assertSame('CUSTOM-external-order-1', $this->app->make(EventOrderDriver::class)->orderNumber('external-order-1'));
    }
}
