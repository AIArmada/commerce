<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Steps\ResolveCustomerStep;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentCustomerData;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentSubjectContext;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentSubjectDriverInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentSubjectResolverInterface;
use AIArmada\CommerceSupport\Contracts\Payment\ResolvedPaymentSubject;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Contacting\Data\ContactMethodData;
use AIArmada\Contacting\Features\ContactMethods\Models\ContactMethod;
use AIArmada\Customers\Features\Identity\Actions\CreateCustomer;
use AIArmada\Customers\Features\Identity\Actions\CustomerResolver;
use AIArmada\Customers\Features\Identity\Actions\LinkCustomerToPerson;
use AIArmada\Customers\Features\Identity\Actions\LinkCustomerToUser;
use AIArmada\Customers\Features\Identity\Actions\UpdateCustomerProfile;
use AIArmada\Customers\Features\Identity\Services\CustomersPaymentSubjectDriver;
use AIArmada\Customers\Features\Identity\Support\CustomerProfileNormalizer;
use AIArmada\Customers\Models\Customer;

use function Pest\Laravel\actingAs;

describe('ResolveCustomerStep', function (): void {
    it('uses the authenticated actor as the billable subject when checkout prefers actors', function (): void {
        config()->set('checkout.payment.prefer_actor', true);

        $user = User::factory()->create([
            'name' => 'Account Buyer',
            'email' => 'account-buyer@example.com',
        ]);

        actingAs($user);

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-actor-1',
            'selected_payment_gateway' => 'chip',
            'billing_data' => [
                'email' => $user->email,
                'name' => $user->name,
            ],
        ]);

        app(ResolveCustomerStep::class)->handle($session);

        $session->refresh();

        expect($session->customer_id)->toBeNull()
            ->and($session->billable_type)->toBe($user->getMorphClass())
            ->and($session->billable_id)->toBe((string) $user->getKey())
            ->and($session->billable?->is($user))->toBeTrue()
            ->and(ContactMethod::query()
                ->where('type', 'email')
                ->where('normalized_value', $user->email)
                ->exists())->toBeFalse();
    });

    it('does not create a guest customer from billing and shipping data for direct-capable gateways', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-guest-1',
            'selected_payment_gateway' => 'chip',
            'billing_data' => [
                'email' => 'guest@example.com',
                'first_name' => 'Guest',
                'last_name' => 'User',
                'line1' => '123 Guest Lane',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country' => 'MY',
            ],
            'shipping_data' => [
                'email' => 'guest@example.com',
                'name' => 'Guest User',
                'line1' => '456 Shipping Road',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country' => 'MY',
            ],
        ]);

        $step = app(ResolveCustomerStep::class);
        $step->handle($session);

        $session->refresh();

        expect($session->customer_id)->toBeNull()
            ->and(Customer::query()->whereHas('contactMethods', function ($query): void {
                $query->where('type', 'email')
                    ->where('normalized_value', 'guest@example.com');
            })->exists())->toBeFalse();
    });

    it('still creates a guest customer before payment when the gateway requires a persisted billable model', function (): void {
        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-cashier-guest-1',
            'selected_payment_gateway' => 'cashier',
            'billing_data' => [
                'email' => 'cashier-guest@example.com',
                'first_name' => 'Cashier',
                'last_name' => 'Guest',
                'line1' => '123 Guest Lane',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country' => 'MY',
            ],
            'shipping_data' => [
                'email' => 'cashier-guest@example.com',
                'name' => 'Cashier Guest',
                'line1' => '456 Shipping Road',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country' => 'MY',
            ],
        ]);

        $step = app(ResolveCustomerStep::class);
        $step->handle($session);

        $session->refresh();
        $customer = OwnerContext::withOwner(null, function () use ($session): ?Customer {
            return Customer::find($session->customer_id);
        });
        $customerContactExists = OwnerContext::withOwner(null, function () use ($customer): bool {
            return $customer?->contactMethods()
                ->where('type', 'email')
                ->where('normalized_value', 'cashier-guest@example.com')
                ->exists() ?? false;
        });
        $customerAddressCount = OwnerContext::withOwner(null, function () use ($customer): int {
            return $customer?->addresses()->count() ?? 0;
        });

        expect($customer)->not->toBeNull()
            ->and($customer->is_guest)->toBeTrue()
            ->and($customerContactExists)->toBeTrue()
            ->and($customerAddressCount)->toBe(2);
    });

    it('merges a guest customer into an authenticated customer when the gateway requires pre-payment customer materialization', function (): void {
        $user = User::factory()->create([
            'email' => 'registered@example.com',
        ]);

        [$userCustomer, $guestCustomer] = OwnerContext::withOwner(null, function () use ($user): array {
            $userCustomer = Customer::create([
                'first_name' => 'Registered',
                'last_name' => 'User',
                'email' => 'registered@example.com',
            ]);
            $userCustomer->forceFill(['user_id' => $user->id, 'is_guest' => false])->save();
            $userCustomer->addContactMethod(ContactMethodData::email('registered@example.com'));

            $guestCustomer = Customer::create([
                'first_name' => 'Guest',
                'last_name' => 'Checkout',
                'email' => 'guest@example.com',
            ]);
            $guestCustomer->forceFill(['is_guest' => true])->save();
            $guestCustomer->addContactMethod(ContactMethodData::email('guest@example.com'));

            $mergeAddress = Address::create([
                'line1' => '789 Merge Street',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country_code' => 'MY',
            ]);
            $guestCustomer->attachAddress($mergeAddress, type: 'billing', isPrimary: true);

            return [$userCustomer, $guestCustomer];
        });

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-merge-1',
            'selected_payment_gateway' => 'cashier',
            'customer_id' => $guestCustomer->id,
            'billing_data' => [
                'email' => 'registered@example.com',
                'first_name' => 'Registered',
                'last_name' => 'User',
                'line1' => '789 Merge Street',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country' => 'MY',
            ],
        ]);

        actingAs($user);

        $step = app(ResolveCustomerStep::class);
        $step->handle($session);

        $session->refresh();
        $resolvedSession = OwnerContext::withOwner(null, function () use ($session): CheckoutSession {
            return $session->fresh(['customer']);
        });
        $userCustomerAddressCount = OwnerContext::withOwner(null, function () use ($userCustomer): int {
            return $userCustomer->fresh()->addresses()->count();
        });
        $guestExists = OwnerContext::withOwner(null, function () use ($guestCustomer): bool {
            return Customer::query()->whereKey($guestCustomer->id)->exists();
        });

        expect($resolvedSession->customer_id)->toBe($userCustomer->id)
            ->and($guestExists)->toBeFalse()
            ->and($userCustomerAddressCount)->toBe(1);
    });

    it('stores a resolved non-customer billable subject on the checkout session', function (): void {
        $user = User::factory()->create([
            'email' => 'billable@example.com',
        ]);

        app(PaymentSubjectResolverInterface::class)->register(new class($user) implements PaymentSubjectDriverInterface
        {
            public function __construct(private readonly User $user) {}

            public function getIdentifier(): string
            {
                return 'test-billable-user';
            }

            public function getPriority(): int
            {
                return 1000;
            }

            public function supports(PaymentSubjectContext $context): bool
            {
                return ($context->billingData['email'] ?? null) === $this->user->email;
            }

            public function resolve(PaymentSubjectContext $context): ?ResolvedPaymentSubject
            {
                return new ResolvedPaymentSubject(
                    subject: EloquentRecordReference::fromModel($this->user),
                    paymentCustomer: new PaymentCustomerData(
                        email: $this->user->email,
                        name: $this->user->name,
                    ),
                    isGuest: false,
                    resolvedBy: $this->getIdentifier(),
                );
            }
        });

        $session = CheckoutSession::forceCreate([
            'cart_id' => 'cart-billable-1',
            'billing_data' => [
                'email' => 'billable@example.com',
                'name' => $user->name,
            ],
        ]);

        $step = app(ResolveCustomerStep::class);
        $step->handle($session);

        $session->refresh();

        expect($session->customer_id)->toBeNull()
            ->and($session->billable_type)->toBe($user->getMorphClass())
            ->and($session->billable_id)->toBe($user->id)
            ->and($session->billable?->is($user))->toBeTrue();
    });

    it('maps address country codes onto the resolved payment customer', function (): void {
        $customer = OwnerContext::withOwner(null, function (): Customer {
            $customer = Customer::query()->create([
                'first_name' => 'Payment',
                'last_name' => 'Country',
                'email' => 'payment-country@example.com',
            ]);
            $customer->forceFill(['status' => 'active', 'is_guest' => false])->save();
            $customer->addContactMethod(ContactMethodData::email('payment-country-' . uniqid() . '@example.com'));
            $customer->addContactMethod(ContactMethodData::phone('+60123456789', countryCode: 'MY'));

            $billingAddress = Address::create([
                'line1' => '123 Billing Street',
                'city' => 'Kuala Lumpur',
                'postcode' => '50000',
                'country_code' => 'SG',
            ]);
            $customer->attachAddress($billingAddress, type: 'billing', isPrimary: true);

            $shippingAddress = Address::create([
                'line1' => '456 Shipping Road',
                'city' => 'Sydney',
                'postcode' => '2000',
                'country_code' => 'AU',
            ]);
            $customer->attachAddress($shippingAddress, type: 'shipping', isPrimary: true);

            return $customer;
        });

        $driver = new CustomersPaymentSubjectDriver(new CustomerResolver(
            new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson),
            new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson),
            new LinkCustomerToUser,
        ));

        $resolved = $driver->resolve(new PaymentSubjectContext(
            gateway: 'chip',
            subject: EloquentRecordReference::fromModel($customer),
            source: 'checkout.resolve_customer',
        ));

        expect($resolved)->not->toBeNull()
            ->and($resolved?->paymentCustomer?->getCustomerCountry())->toBe('SG')
            ->and($resolved?->paymentCustomer?->getBillingCountry())->toBe('SG')
            ->and($resolved?->paymentCustomer?->getShippingCountry())->toBe('AU');
    });

    it('resolves email and phone from contacting rows', function (): void {
        $customer = OwnerContext::withOwner(null, function (): Customer {
            $customer = Customer::query()->create([
                'first_name' => 'Payment',
                'last_name' => 'Contacting',
            ]);
            $customer->forceFill(['status' => 'active', 'is_guest' => false])->save();

            $customer->addContactMethod(ContactMethodData::email('contacting@example.com'));
            $customer->addContactMethod(ContactMethodData::phone('+60987654321', countryCode: 'MY'));

            return $customer;
        });

        $driver = new CustomersPaymentSubjectDriver(new CustomerResolver(
            new CreateCustomer(new CustomerProfileNormalizer, new LinkCustomerToPerson),
            new UpdateCustomerProfile(new CustomerProfileNormalizer, new LinkCustomerToPerson),
            new LinkCustomerToUser,
        ));

        $resolved = $driver->resolve(new PaymentSubjectContext(
            gateway: 'chip',
            subject: EloquentRecordReference::fromModel($customer),
            source: 'checkout.resolve_customer',
        ));

        expect($resolved)->not->toBeNull()
            ->and($resolved?->paymentCustomer?->getCustomerEmail())->toBe('contacting@example.com')
            ->and($resolved?->paymentCustomer?->getCustomerPhone())->toBe('+60987654321');
    });
});
