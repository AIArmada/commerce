---
title: Checkout Steps
---

# Checkout Steps

The checkout process is divided into modular steps that can be customized, reordered, or replaced.

## Built-in Steps

The default order comes from `config('checkout.steps.order')` and is listed
below in that order.

### ValidateCartStep

Validates the cart before checkout:

- Ensures cart exists and has items
- Validates item availability
- Checks purchasable constraints

For contextual buyables, `ValidateCartStep` also verifies each
`purchase_context_fingerprint` and runs the optional
`ContextualBuyableValidatorInterface`. This check precedes the
composite-snapshot fast path so nesting cannot bypass it. The validation
is read-only; applications must still reserve scarce resources atomically
through their booking or checkout allocation service.

### ResolveCustomerStep

Resolves customer information:

- Resolves existing customer or billable subjects before payment
- Associates any existing subject with the checkout session
- Leaves direct-capable guest flows side-effect free before payment

### CalculatePricingStep

Calculates item and cart totals:

- Applies price list rules
- Calculates line item totals
- Computes subtotals

### ApplyDiscountsStep

Applies promotions and vouchers:

- Evaluates promotion rules
- Applies voucher codes
- Calculates discount amounts

### CalculateShippingStep

Calculates shipping costs:

- Evaluates shipping methods
- Calculates shipping rates
- Updates session with costs

### CalculateTaxStep

Computes applicable taxes:

- Determines tax zone
- Applies tax rates
- Calculates tax totals
- Writes the canonical per-line `tax_data` snapshot described in [Package Integrations](08-integrations.md#canonical-tax-snapshot)

### ReserveInventoryStep

Reserves inventory for items as a single group:

- Creates a group reservation (one reference for the entire cart)
- Stores outcome in `pricing_data.inventory_reservation` (contains `reference`, `state`, `expires_at`)
- Sets `pricing_data.reservations_expire_at` for upstream consumers
- Compensates by releasing the entire reference group
- Runs before `process_payment` by default and moves to the start of the post-payment phase when `integrations.inventory.reserve_before_payment` is `false`

### ReserveScopedCapacityStep and CommitScopedCapacityStep

An application can bind `ScopedCapacityCheckoutProviderInterface` to derive
`list<ScopedCapacityLine>` from the frozen checkout cart snapshot. When bound
and the Inventory package is installed, Checkout registers two additional
optional steps: `reserve_scoped_capacity` before payment and
`commit_scoped_capacity` after `create_order`.

```php
use AIArmada\Checkout\Contracts\ScopedCapacityCheckoutProviderInterface;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Inventory\Data\ScopedCapacityLine;

final class CheckoutCapacityProvider implements ScopedCapacityCheckoutProviderInterface
{
    public function linesFor(CheckoutSession $session): array
    {
        // Read reviewed selections, resolve and aggregate application
        // resources and scope keys. Do not trust arbitrary client values.
        return [
            new ScopedCapacityLine('resource-id', 'window-key', 2),
        ];
    }
}
```

The reserve step records a reference on the CheckoutSession and releases
uncommitted holds through the step compensation mechanism. The confirm step
commits the hold to the created order. Retry uses the same reference.
Unbound applications run neither step. Committed capacity is irreversible
through the temporary-hold release API; applications must use their own
domain cancellation/credit workflow for confirmed bookings.

### ProcessPaymentStep

Processes the payment:

- Creates payment request
- Calls payment gateway
- Handles payment result

### PersistCustomerStep

Persists customer information after payment succeeds:

- Creates or syncs the customer record from checkout payload data
- Merges or promotes guest customers when an authenticated actor is known
- Updates the checkout session before `CreateOrderStep` runs

### CreateOrderStep

Creates the order record:

- Generates order from session
- Creates order items
- Sets order addresses
- Reconciles canonical checkout tax lines and bounded line discounts before writing items; missing or mismatched snapshots fail closed
- Reconciles the payment reference, amount, and currency against the session and the persisted order before confirming payment; drift records a `payment_data.*_reconciliation` diagnostic and skips confirmation

### DispatchDocumentGenerationStep

Dispatches document generation:

- Queues invoice generation when checkout document generation is explicitly enabled
- Queues receipt creation when checkout document generation is explicitly enabled
- Queues generation and emits `DocumentsDispatched` after the checkout transaction commits

### Optional Package-Contributed Steps

Event-ticketing steps are not part of checkout's core defaults. When the events
integration is installed, its tagged `StepContributor` may add
`create_event_registrations`; it adds `issue_event_passes` only when
`events.features.auto_issue_passes` is enabled. Other integrations can use the
same contributor seam without adding their steps to `config/checkout.php`.

## Step Result

Each step returns a `StepResult`:

```php
use AIArmada\Checkout\Data\StepResult;

// Success
$result = StepResult::success('step_name', 'Step completed', ['key' => 'value']);

// Skipped
$result = StepResult::skipped('step_name', 'Conditions not met');

// Failed
$result = StepResult::failed('step_name', 'Error message', ['field' => 'error']);

// Check result
$result->isSuccessful(); // true for Completed or Skipped
$result->status;         // StepStatus enum
$result->data;           // Additional data
$result->errors;         // Validation errors
```

## Creating Custom Steps

### Step Interface

Implement `CheckoutStepInterface`:

```php
<?php

namespace App\Checkout\Steps;

use AIArmada\Checkout\Contracts\CheckoutStepInterface;
use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;

class CustomValidationStep implements CheckoutStepInterface
{
    public function getIdentifier(): string
    {
        return 'custom_validation';
    }

    public function getName(): string
    {
        return 'Custom Validation';
    }

    public function validate(CheckoutSession $session): array
    {
        // Return validation errors keyed by field, or an empty array to proceed.
        return [];
    }

    public function handle(CheckoutSession $session): StepResult
    {
        // Your validation logic
        if ($this->isValid($session)) {
            return StepResult::success(
                $this->getIdentifier(),
                'Custom validation passed',
                ['validated_at' => now()]
            );
        }

        return StepResult::failed(
            $this->getIdentifier(),
            'Custom validation failed',
            ['reason' => 'Some validation error']
        );
    }

    public function canSkip(CheckoutSession $session): bool
    {
        return false; // Or conditional logic
    }

    public function compensate(CheckoutSession $session): StepResult
    {
        // Return a durable compensation result.
        return StepResult::compensated($this->getIdentifier(), 'Nothing to compensate');
    }

    public function getDependencies(): array
    {
        return ['validate_cart']; // Must run after validate_cart
    }

    private function isValid(CheckoutSession $session): bool
    {
        // Your validation logic
        return true;
    }
}
```

### Registering Custom Steps via Contributors

Register step factories by implementing `StepContributor` and tagging your service provider:

```php
use AIArmada\Checkout\Contracts\StepContributor;

final class CustomStepContributor implements StepContributor
{
    /** @return array<string, \Closure(): CheckoutStepInterface> */
    public function steps(): array
    {
        return [
            'custom_validation' => fn (): CheckoutStepInterface => new CustomValidationStep(),
        ];
    }
}
```

Tag the contributor in your service provider:

```php
public function boot(): void
{
    $this->app->tag(CustomStepContributor::class, 'checkout.steps');
}
```

The registry collects all tagged contributors during provider boot, registers their lazy factories, then freezes itself — making step resolution deterministic and safe under long-lived workers.

Or via config:

```php
// config/checkout.php
'steps' => [
    'order' => [
        'validate_cart',
        'custom_validation', // Add your step
        'calculate_pricing',
        // ...
    ],
],
```

## Step Dependencies

Steps can declare dependencies:

```php
public function getDependencies(): array
{
    return ['validate_cart', 'resolve_customer'];
}
```

Checkout validates dependencies before executing a step, but the configured step order still determines the actual sequence. For the built-in inventory step, prefer `integrations.inventory.reserve_before_payment` over manually swapping `reserve_inventory` and `process_payment` in `steps.order`.

For built-in steps, `create_order` depends on `persist_customer`. Keep `persist_customer` enabled whenever `create_order` is enabled. Checkout now validates this configuration at boot and throws a `RuntimeException` if violated.

## Conditional Execution

Steps can skip execution based on conditions:

```php
public function canSkip(CheckoutSession $session): bool
{
    // Skip when the cart snapshot has no line items.
    return ($session->cart_snapshot['items'] ?? []) === [];
}
```

## Compensation Support

Implement compensation for reversible steps. Checkout invokes compensation in
reverse order for completed, failed, and interrupted steps. The result is
recorded in the session's compensation audit log:

```php
public function compensate(CheckoutSession $session): StepResult
{
    // Called when a later step fails or throws
    // Undo this step's changes and report the outcome.

    $reference = data_get($session->pricing_data ?? [], 'inventory_reservation.reference');
    if (is_string($reference) && $reference !== '') {
        app(\AIArmada\Checkout\Integrations\InventoryAdapter::class)->release($reference);
    }

    return StepResult::compensated($this->getIdentifier(), 'Reservation released');
}
```

Payment steps must use a processor implementing `PaymentCompensationInterface`
so completed payments are refunded and incomplete payments are voided.

## Disabling Steps

Disable steps via config:

```php
'steps' => [
    'enabled' => [
        'reserve_inventory' => false, // Disable inventory
        'calculate_tax' => false,     // Disable tax
    ],
],
```

Or by tagging a `StepContributor` that does not register disabled steps.

## Reordering Steps

Change execution order via config:

```php
'steps' => [
    'order' => [
        'validate_cart',
        'calculate_tax',        // Tax before pricing
        'calculate_pricing',
        // ...
    ],
],
```

Config-driven ordering is applied during provider boot before the registry freezes. Order configuration is the preferred reordering mechanism.

## Step Events

Each step dispatches events:

```php
// After successful execution
CheckoutStepCompleted::class

// After failed execution
CheckoutStepFailed::class
```

Listen for specific steps:

```php
Event::listen(CheckoutStepCompleted::class, function ($event) {
    if ($event->stepIdentifier === 'create_order') {
        // Order was just created
    }
});
```

## Step Executor

The step loop lives in `StepExecutor`, which owns step iteration, skip rules, redirect exits, failure exits, and dependency validation. Both `CheckoutService::processCheckout()` and retry/continue paths delegate to this shared executor.

## Step Order Policy

Step ordering helpers (`resolveInventoryStepOrder`, `enforceStepDependencyOrder`) are isolated in `CheckoutStepOrderPolicy`. The policy is applied during provider boot before the registry freezes, ensuring order is configured once and immutable at runtime.
