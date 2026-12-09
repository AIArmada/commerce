<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Actions;

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Events\SubscriptionCreated;
use AIArmada\Cashier\Facades\Cashier;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Queries\BillableOptionsQuery;
use AIArmada\Cashier\Queries\CustomerPaymentMethodsQuery;
use AIArmada\Cashier\Support\ActionGuard;
use AIArmada\Cashier\Support\BillingOwnerScope;
use AIArmada\Cashier\Support\GatewayDetector;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final readonly class CreateCustomerSubscription
{
    /** @param array<string, mixed> $data */
    public function handle(Model $actor, array $data): Model
    {
        $billableModel = BillingOwnerScope::requireBillableModel();

        if (! is_a($billableModel, Model::class, true)) {
            throw new RuntimeException('Configured cashier billable model must be an Eloquent model.');
        }

        $billable = app(BillableOptionsQuery::class)->find($actor, (string) ($data['billable_id'] ?? ''));

        if ($billable === null || ! $billable instanceof Model) {
            throw new AuthorizationException('Selected customer is not accessible.');
        }

        if (! $billable instanceof BillableContract) {
            throw new RuntimeException('Configured cashier billable model must implement BillableContract.');
        }

        if (! app(SubscriptionPolicy::class)->create($actor, $billable)) {
            throw new AuthorizationException('Selected customer is not accessible.');
        }

        ActionGuard::assertBillableInScope($billable);

        $gateway = $data['gateway'];

        $gatewayDetector = app(GatewayDetector::class);

        if (! $gatewayDetector->isAvailable($gateway)) {
            throw new RuntimeException("Selected gateway is not available: {$gateway}");
        }

        $paymentMethod = $data['payment_method'] ?? null;

        if ($paymentMethod !== null && $paymentMethod !== '') {
            $ownedMethod = is_string($paymentMethod)
                ? app(CustomerPaymentMethodsQuery::class)->find($billable, $gateway, $paymentMethod, $actor)
                : null;

            if ($ownedMethod === null) {
                throw new AuthorizationException('Selected payment method is not accessible.');
            }

            $paymentMethod = $ownedMethod->id();
        }

        $builder = Cashier::gateway($gateway)
            ->newSubscription($billable, $data['type'] ?? 'default', $data['plan_id']);

        if (isset($data['quantity']) && $data['quantity'] > 1) {
            $builder->quantity((int) $data['quantity']);
        }

        if (! empty($data['has_trial']) && ! empty($data['trial_days'])) {
            $builder->trialDays((int) $data['trial_days']);
        }

        $subscription = is_string($paymentMethod) && $paymentMethod !== ''
            ? $builder->create($paymentMethod)
            : $builder->create();

        SubscriptionCreated::dispatch($subscription, $billable);

        return $billable;
    }
}
