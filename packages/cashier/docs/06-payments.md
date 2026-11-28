---
title: Payments
---

# Payments

This guide covers one-time charges, hosted checkout, payment methods, invoices, and customer sync.

## One-Time Charges

### Basic Charge

```php
$payment = $user->chargeWithGateway(1000, $paymentMethodId);

if ($payment->isSucceeded()) {
    $transactionId = $payment->id();
}
```

### Charge with Options

```php
$payment = $user->chargeWithGateway(2500, $paymentMethodId, options: [
    'description' => 'One-time purchase',
    'metadata' => [
        'order_id' => $order->id,
        'product' => 'Premium Widget',
    ],
]);
```

### Frozen Provider Customer

Checkout replays freeze the provider-facing customer independently of the local
billable. The Stripe gateway honors these internal options when they are
present:

| Option | Meaning |
|--------|---------|
| `provider_customer_frozen` | When `true`, the supplied id is authoritative even when it is null. |
| `provider_customer_id` | The Stripe `cus_...` id observed at claim time. |

A frozen id wins over the billable's current `stripe_id`. A frozen null removes
the `customer` parameter instead of falling back to the model's current id. The
gateway strips both options (and the CHIP `client`/`client_frozen` keys) before
calling Stripe.

### Charge on a Specific Gateway

```php
$payment = $user->chargeWithGateway(5000, $paymentMethodId, 'chip', [
    'description' => 'Local Malaysian payment',
]);
```

### Handling Payment Status

```php
$payment = $user->chargeWithGateway(1000, $paymentMethodId);

if ($payment->isSucceeded()) {
    $amount = $payment->amount();
    $currency = $payment->currency();
} elseif ($payment->requiresAction() || $payment->requiresRedirect()) {
    return redirect($payment->redirectUrl());
} elseif ($payment->isFailed()) {
    report($payment->errorCode());
}
```

## Checkout Sessions

Checkout builders are gateway-specific under the hood, but you create them through the unified wrapper.

### Basic Checkout

```php
$checkout = $user->checkoutWithGateway('stripe')
    ->price('price_product_a')
    ->price('price_product_b', 2)
    ->successUrl(route('checkout.success'))
    ->cancelUrl(route('checkout.cancel'))
    ->create();

// HTTP responses belong to the application entry point.
return redirect($checkout->url());
```

### Using `prices()`

```php
$checkout = $user->checkoutWithGateway('stripe')
    ->prices([
        'price_product_a' => 1,
        'price_product_b' => 2,
    ])
    ->successUrl(route('checkout.success'))
    ->cancelUrl(route('checkout.cancel'))
    ->metadata([
        'order_id' => $order->id,
        'user_id' => $user->id,
    ])
    ->create();
```

### Subscription Checkout

```php
$checkout = $user->checkoutWithGateway('stripe')
    ->price('price_monthly_subscription')
    ->mode('subscription')
    ->trialDays(14)
    ->successUrl(route('subscription.success'))
    ->cancelUrl(route('subscription.cancel'))
    ->create();
```

### CHIP Checkout

CHIP has no pre-configured price IDs, so every product needs an explicit amount in minor units.
Use `product()` (or the `"name:amountInCents"` shorthand); a bare `price()` name throws instead
of posting a zero-amount purchase:

```php
$checkout = $user->checkoutWithGateway('chip')
    ->product('Standard Plan', 250000, 1)
    ->successUrl(route('checkout.success'))
    ->cancelUrl(route('checkout.cancel'))
    ->create();
```

### Retrieving Checkout Status

```php
use AIArmada\Cashier\Facades\Cashier;

$checkout = Cashier::gateway('stripe')->retrieveCheckout($checkoutId);

if ($checkout && $checkout->isComplete()) {
    // Checkout reached a terminal state.
}

if ($checkout && $checkout->isSuccessful()) {
    // Payment completed.
}

if ($checkout && $checkout->isExpired()) {
    // Customer must start over.
}
```

## Payment Methods

### Listing Payment Methods

```php
$allMethods = $user->allGatewayPaymentMethods();

$stripeCards = $user->gatewayPaymentMethods('stripe', 'card');
$chipMethods = $user->gatewayPaymentMethods('chip');

$defaultStripeMethod = $user->defaultGatewayPaymentMethod('stripe');
```

### Inspecting a Payment Method

```php
$paymentMethod = $user->gatewayPaymentMethods('stripe')
    ->first(fn ($method) => $method->id() === 'pm_xxx');

if ($paymentMethod) {
    $paymentMethod->gateway();
    $paymentMethod->type();
    $paymentMethod->brand();
    $paymentMethod->lastFour();
    $paymentMethod->expirationMonth();
    $paymentMethod->expirationYear();
    $paymentMethod->isDefault();
}
```

### Deleting a Payment Method

```php
$paymentMethod = $user->gatewayPaymentMethods('stripe')
    ->first(fn ($method) => $method->id() === 'pm_xxx');

$paymentMethod?->delete();
```

> **info**
> Attaching payment methods, updating default methods, or using setup intents remains
> gateway-native behavior. Use the installed gateway package directly when you need those write APIs.

### CHIP Setup Intents

CHIP implements setup intents as zero-amount setup purchases. They require an
explicit idempotency key so a retried request reuses the original purchase:

```php
use Illuminate\Support\Str;

$setupAttemptKey = (string) Str::uuid();

$checkout = $user->createGatewaySetupIntent('chip', [
    'idempotency_key' => $setupAttemptKey,
    'success_url' => route('billing.payment-methods'),
    'cancel_url' => route('billing.payment-methods'),
]);
```

Persist or otherwise retain the key for the lifetime of the setup attempt and
reuse it after a timeout or transport failure. A missing CHIP key is rejected;
the gateway does not create an unprotected setup purchase.

## Invoices

### Listing Invoices

```php
$stripeInvoices = $user->gatewayInvoices('stripe');

$stripeInvoicesIncludingPending = $user->gatewayInvoices('stripe', [
    'include_pending' => true,
]);

$allInvoices = $user->allGatewayInvoices([
    'include_pending' => true,
]);
```

Stripe invoice listings are paid-only by default. Pass `include_pending => true` to
include open or draft invoices; without it the gateway sends `status=paid` and does not
expand the intended contract. CHIP purchase history is not status-filtered.

### Finding an Invoice

```php
$invoice = $user->allGatewayInvoices(['include_pending' => true])
    ->first(fn ($invoice) => $invoice->id() === 'in_xxx');
```

### Invoice Details

```php
if ($invoice) {
    $invoice->gateway();
    $invoice->number();
    $invoice->date();
    $invoice->dueDate();
    $invoice->status();
    $invoice->total();
    $invoice->subtotal();
    $invoice->tax();
    $invoice->currency();
    $invoice->hostedUrl();
    $invoice->pdfUrl();

    foreach ($invoice->items() as $item) {
        $item->description();
        $item->quantity();
        $item->unitAmount();   // formatted string
        $item->rawUnitAmount(); // integer minor units
        $item->total();        // formatted string
        $item->rawTotal();     // integer minor units
    }
}
```

### Downloading / Viewing Invoices

```php
return $invoice->download();

return $invoice->view();
```

> **info**
> On CHIP both `download()` and `view()` redirect to the invoice's `hostedUrl()` (falling back to
> `/` when CHIP has none) — they do not render a PDF locally. Only Stripe returns the file bytes.

## Customer Sync

```php
$customer = $user->createOrGetCustomer(options: [
    'email' => $user->email,
    'name' => $user->name,
]);

$chipCustomer = $user->createOrGetCustomer(gateway: 'chip', options: [
    'email' => $user->email,
    'name' => $user->name,
    'phone' => $user->phone,
]);

$user->syncCustomer(gateway: 'stripe', options: [
    'email' => $user->email,
    'name' => $user->name,
]);
```

## Error Handling

```php
use AIArmada\Cashier\Exceptions\Payment\PaymentActionRequired;
use AIArmada\Cashier\Exceptions\Payment\PaymentFailedException;

try {
    $payment = $user->chargeWithGateway(1000, $paymentMethodId, 'stripe');
} catch (PaymentActionRequired $e) {
    return redirect($e->actionUrl());
} catch (PaymentFailedException $e) {
    report([
        'gateway' => $e->gateway(),
        'payment_id' => $e->paymentId(),
        'error_code' => $e->errorCode(),
    ]);

    return back()->with('error', 'Payment failed: ' . $e->getMessage());
}
```

## Best Practices

### 1. Prefer Explicit Gateways in Cross-Gateway Flows

```php
$payment = $user->chargeWithGateway(1000, $paymentMethodId, 'stripe');
```

### 2. Use Metadata for Traceability

```php
$payment = $user->chargeWithGateway(1000, $paymentMethodId, 'stripe', [
    'metadata' => [
        'order_id' => $order->id,
        'user_id' => $user->id,
        'source' => 'web',
    ],
]);
```

### 3. Handle Idempotency at the Gateway Layer

```php
$payment = $user->chargeWithGateway(1000, $paymentMethodId, 'stripe', [
    'idempotency_key' => 'order_' . $order->id,
]);
```

Mutable Stripe operations are also protected by `cashier.payment_operations.rate_limiting`. Tune the
attempt window in [Configuration](03-configuration.md) for your gateway quota and checkout traffic.

### 4. CHIP Purchase Lifecycle

`ChipGateway` exposes cancel, capture, and release for CHIP purchases:

```php
use AIArmada\Cashier\Facades\Cashier;

$gateway = Cashier::gateway('chip');

$gateway->cancelPurchase($purchaseId);
$gateway->capturePurchase($purchaseId, 5000);
$gateway->releasePurchase($purchaseId);
```

Each operation verifies that the purchase belongs to the current owner before mutating the
provider, and each call counts once against the configured payment-operation limiter. Capture
amounts must be positive, must not exceed `billing.max_amount_minor`, and must not exceed the
authorized purchase total.

### 5. Keep Gateway-Native APIs for Gateway-Native Features

The wrapper is great for unified reads and common write flows. For gateway-specific setup intents,
payment-method attachment flows, or advanced refund controls, call the installed gateway package directly.
