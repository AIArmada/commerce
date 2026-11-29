<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Steps;

use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Persistence\CheckoutSessionStore;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentSubjectContext;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentSubjectResolverInterface;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Throwable;

final class ResolveCustomerStep extends AbstractCheckoutStep
{
    public function __construct(
        private readonly PaymentSubjectResolverInterface $paymentSubjectResolver,
    ) {}

    public function getIdentifier(): string
    {
        return 'resolve_customer';
    }

    public function getName(): string
    {
        return 'Resolve Customer';
    }

    /**
     * @return array<string>
     */
    public function getDependencies(): array
    {
        return ['validate_cart'];
    }

    /**
     * @return array<string, string>
     */
    public function validate(CheckoutSession $session): array
    {
        $errors = [];

        // Customer can be resolved from session, authenticated user, or guest checkout
        // This step allows guest checkout by default when no customer_id is set

        return $errors;
    }

    public function handle(CheckoutSession $session): StepResult
    {
        $owner = $session->hasOwner() ? $session->owner : null;

        return OwnerContext::withOwner($owner, function () use ($owner, $session): StepResult {
            $customer = $session->customer_id !== null ? $session->customer : null;
            $billable = $session->billable;
            $billingData = $session->billing_data ?? [];
            $shippingData = $session->shipping_data ?? [];
            $user = auth()->check() ? auth()->user() : null;

            $this->storeCheckoutActorReference($session, $user instanceof Model ? $user : null);

            $resolved = $this->paymentSubjectResolver->resolve(new PaymentSubjectContext(
                gateway: $this->resolveGatewayIdentifier($session),
                actor: EloquentRecordReference::actor($user instanceof Model ? $user : null),
                sessionCustomer: EloquentRecordReference::fromModel($customer),
                sessionBillable: EloquentRecordReference::fromModel($billable),
                billingData: $billingData,
                shippingData: $shippingData,
                metadata: [
                    'checkout_session_id' => $session->id,
                    'prefer_actor' => (bool) config('checkout.payment.prefer_actor', false),
                ],
                owner: EloquentRecordReference::fromModel($owner),
                source: 'checkout.resolve_customer',
            ));

            $subject = EloquentRecordReference::resolve($resolved?->subject);

            if ($subject instanceof Model) {
                $updates = [
                    'billable_type' => $subject->getMorphClass(),
                    'billable_id' => (string) $subject->getKey(),
                ];

                if ($subject instanceof Customer) {
                    $updates['customer_id'] = $subject->id;
                }

                CheckoutSessionStore::persist($session, $updates);
                $session->unsetRelation('customer');
                $session->unsetRelation('billable');

                if ($subject instanceof Customer) {
                    $this->loadCustomerDefaults($session);
                }

                return $this->success('Payment subject resolved', [
                    'customer_id' => $updates['customer_id'] ?? null,
                    'billable_type' => $updates['billable_type'],
                    'billable_id' => $updates['billable_id'],
                ]);
            }

            if ($customer !== null) {
                CheckoutSessionStore::persist($session, [
                    'customer_id' => $customer->id,
                    'billable_type' => $customer->getMorphClass(),
                    'billable_id' => (string) $customer->getKey(),
                ]);
                $session->unsetRelation('customer');
                $session->unsetRelation('billable');

                $this->loadCustomerDefaults($session);

                return $this->success('Customer resolved', [
                    'customer_id' => $customer->id,
                    'billable_type' => $customer->getMorphClass(),
                    'billable_id' => (string) $customer->getKey(),
                ]);
            }

            if ($billable instanceof Model) {
                return $this->success('Billable already resolved', [
                    'billable_type' => $billable->getMorphClass(),
                    'billable_id' => (string) $billable->getKey(),
                ]);
            }

            return $this->success('Proceeding as guest checkout');
        });
    }

    private function storeCheckoutActorReference(CheckoutSession $session, ?Model $user): void
    {
        $actorId = $user?->getKey();
        $paymentData = $session->payment_data ?? [];
        $actorReference = $user !== null && $actorId !== null ? [
            'type' => $user->getMorphClass(),
            'id' => (string) $actorId,
        ] : null;

        if (array_key_exists('checkout_actor', $paymentData) && $paymentData['checkout_actor'] === $actorReference) {
            return;
        }

        $paymentData['checkout_actor'] = $actorReference;

        CheckoutSessionStore::persist($session, ['payment_data' => $paymentData]);
    }

    private function loadCustomerDefaults(CheckoutSession $session): void
    {
        if (! class_exists(Customer::class)) {
            return;
        }

        $customer = $session->customer;

        if ($customer === null) {
            return;
        }

        $billingData = $session->billing_data ?? [];
        $shippingData = $session->shipping_data ?? [];

        if (empty($billingData)) {
            $billingAddress = $customer->primaryAddress('billing');

            if ($billingAddress !== null) {
                $billingData = $billingAddress->attributesToArray();
            }
        }

        if (empty($shippingData)) {
            $shippingAddress = $customer->primaryAddress('shipping');

            if ($shippingAddress !== null) {
                $shippingData = $shippingAddress->attributesToArray();
            }
        }

        if ($billingData !== ($session->billing_data ?? []) || $shippingData !== ($session->shipping_data ?? [])) {
            CheckoutSessionStore::persist($session, [
                'billing_data' => $billingData,
                'shipping_data' => $shippingData,
            ]);
        }
    }

    private function resolveGatewayIdentifier(CheckoutSession $session): string
    {
        if (is_string($session->selected_payment_gateway) && $session->selected_payment_gateway !== '') {
            return $session->selected_payment_gateway;
        }

        if (app()->bound(PaymentGatewayResolverInterface::class)) {
            try {
                return app(PaymentGatewayResolverInterface::class)->getDefaultGateway();
            } catch (Throwable) {
                // Fall back to configured default when no processor is registered.
            }
        }

        return (string) config('checkout.payment.default_gateway', 'chip');
    }
}
