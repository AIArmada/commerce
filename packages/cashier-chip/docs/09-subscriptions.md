---
title: Subscriptions
---

# Subscriptions

Cashier CHIP provides local subscription management. Unlike Stripe, CHIP doesn't have native subscription support—subscriptions are managed in your database and charged using recurring tokens.

## How It Works

1. Customer subscribes → Creates local subscription record
2. Subscription stores → Price, interval, next billing date, recurring token
3. Scheduled command → Claims a `RenewalAttempt` and charges the recurring token
4. Webhook confirms → Updates subscription status

## Renewal ownership

When owner scoping is enabled, each `RenewalAttempt` is assigned the same owner as its parent
subscription. `RenewalAttempt::query()` and renewal command writes are filtered and guarded by the
current owner context, so scheduled jobs must run through the package's owner-aware execution
path.

`cashier_chip_renewal_attempts` carries an indexed nullable owner tuple inherited from the parent subscription. Attempts whose subscription is missing or
ownerless remain global and are not returned by owner-scoped queries unless global rows are
explicitly included.

## Renewal idempotency

Renewal charges carry an idempotency key derived from the attempt id (`renewal-{attempt_id}`),
so transport retries cannot double-charge the same attempt. Renewal selects
`Subscription::recurringToken()` first and falls back to the customer's default payment method
only when the subscription has no token of its own.

The provider purchase ID is persisted on the attempt immediately after the purchase is created
and before the recurring-token charge is sent. If the charge transport fails, the attempt stays
`unknown` with that purchase ID, and the next run resolves the purchase via `getPurchase` instead
of reissuing a possibly accepted mutation. A renewal whose durable idempotency reservation cannot
be resolved fails closed as `IDEMPOTENCY_RECONCILIATION_REQUIRED` rather than looping. Webhook
deliveries are deduplicated by `purchase_id`, and webhooks never resurrect canceled
subscriptions. Renewals charge `renewalAmount()` (items minus any in-window coupon discount);
fully-discounted ($0) renewals auto-complete locally — no charge is attempted, no payment
method is required, the billing date advances, and `SubscriptionRenewed` is dispatched
with a `null` purchase ID.

Successful settlement advances from the existing `next_billing_at` anchor, not from the
webhook arrival time, so late payments do not drift the billing calendar.

Renewal claims that expire without an outcome fail closed instead of wedging the
subscription: the attempt is marked failed with `last_error_code = CLAIM_EXPIRED`, the
subscription moves to Past Due, and a warning is logged. Recovery happens through the
webhook path, and the claim-level guard means an expired claim is never re-executed.

### Renewal tuning keys

> **warning**
> `cashier-chip.renewals.chunk_size` and `cashier-chip.renewals.lease_minutes` are read by
> `cashier-chip:renew-subscriptions` and `ClaimRenewalAttempt`, but they are **not** in the shipped
> `config/cashier-chip.php`. The only effective values are the inline fallbacks — `chunk_size` 100
> and `lease_minutes` 30 — unless you publish the config and add the keys yourself.

## Settled-period reconciliation hook

When a second *distinct* purchase arrives for an already-settled billing period, the
settle transaction rolls back without extending the subscription. A paid event that matches a
period held only by a terminal `failed` or `skipped` renewal attempt settles normally: the paid
purchase is recorded as a completed attempt with a null period key (the unique allows multiple
nulls) and the failed audit row is preserved. Live `claimed`/`unknown` claims and completed or
mismatched holders still produce the conflict hook. This is safe against
gateway double-charges, but the money still needs host reconciliation (refund, credit,
or manual extension).

The same hook fires when a paid purchase does not match the locked renewal amount or
the billable's preferred currency. The subscription is left untouched (status and
billing dates unchanged) and the attempt is terminally recorded as `mismatch` with the
actual gateway-charged amount in `amount_minor`, a cleared lease, `completed_at` set,
and `last_error_code` of `AMOUNT_MISMATCH` or `CURRENCY_MISMATCH`. A mismatched
`purchase_id` counts as already processed, so redelivery cannot re-apply or duplicate
the hook. When the billing period is free, the mismatch keeps the period key and
occupies the period unique, so automatic renewal cannot silently restart the period —
the host must reconcile first. When the period is already held by an unrelated pending
claim, the mismatch receipt uses a null period key (the unique allows multiple nulls)
so the pending claim is preserved for the correct purchase; the event and log still
carry the known billing-period key plus full amount reconciliation.

The expected amount comes from the immutable renewal-attempt amount when the purchase
matches an active claim for that billing period. Without a matching claim, it comes
from the subscription's current renewal amount. A price change after a claim therefore
does not change the amount that claim authorizes.

Hosts should listen for `AIArmada\CashierChip\Events\SettledPeriodPurchaseConflict`,
which carries the subscription `RecordReference`, the `purchaseId` requiring reconciliation, and the
`periodKey`. For amount or currency mismatches it additionally carries
`expectedAmountMinor`, `actualAmountMinor`, `expectedCurrency`, and `actualCurrency`
(`null` for distinct-purchase collisions). A warning is also logged with the same
identifiers. Both the event and the log publish after commit, so an outer rollback
suppresses them.

```php
use AIArmada\CashierChip\Events\SettledPeriodPurchaseConflict;

protected $listen = [
    SettledPeriodPurchaseConflict::class => [
        ReconcileDuplicateSettledPurchase::class,
    ],
];
```

## Creating Subscriptions

Use `AIArmada\CashierChip\Billing\SubscriptionBuilder` for the Laravel-facing fluent API. The builder submits an immutable `SubscriptionDraft` to the `Features\Subscriptions\Api\CreateSubscription` contract; the feature owns persistence and returns a `RecordReference`.

```php
$subscription = $builder->create($recurringToken);
```

### Basic Subscription

```php
// Create a monthly subscription
$subscription = $user->newSubscription('default', 'price_monthly')
    ->monthly()
    ->create();
```

### With Trial Period

```php
// 14-day trial
$subscription = $user->newSubscription('default', 'price_monthly')
    ->trialDays(14)
    ->create();

// Trial until specific date
$subscription = $user->newSubscription('default', 'price_monthly')
    ->trialUntil(now()->addMonth())
    ->create();
```

### With Payment Method

```php
// Use specific recurring token
$subscription = $user->newSubscription('default', 'price_monthly')
    ->create($recurringToken);

// Use default payment method
$subscription = $user->newSubscription('default', 'price_monthly')
    ->create($user->defaultPaymentMethod()?->id());
```

## Coupons and Promotion Codes

Coupon and promotion-code methods require the optional aiarmada/vouchers package. The default
cashier-chip.integrations.vouchers.enabled value auto-detects the package and throws a clear
LogicException when it is missing. Setting the flag to false also makes coupon paths fail
loudly instead of silently skipping validation or usage recording.

Coupon usage recording on a paid webhook is isolated from payment settlement: if voucher
redemption fails after CHIP has taken payment, the subscription or renewal settlement still
commits and a warning with the purchase and coupon identifiers is logged for host reconciliation.

### Via Checkout

Collect payment details during subscription:

```php
$checkout = $user->newSubscription('default', 'price_monthly')
    ->checkout([
        'success_url' => route('subscription.success'),
        'cancel_url' => route('subscription.cancel'),
    ]);

return $checkout->redirect();
```

## Billing Intervals

```php
// Daily billing
$subscription = $user->newSubscription('default', 'price_daily')
    ->daily()
    ->create();

// Weekly billing
$subscription = $user->newSubscription('default', 'price_weekly')
    ->weekly()
    ->create();

// Monthly billing
$subscription = $user->newSubscription('default', 'price_monthly')
    ->monthly()
    ->create();

// Yearly billing
$subscription = $user->newSubscription('default', 'price_yearly')
    ->yearly()
    ->create();

// Custom interval
$subscription = $user->newSubscription('default', 'price_biweekly')
    ->billingInterval('week', 2)  // Every 2 weeks
    ->create();
```

Only `day`, `week`, `month`, and `year` are accepted; anything else throws
`InvalidArgumentException` at the builder and on model save.

## Checking Subscription Status

### Is Subscribed

```php
// Check if user has any active subscription
if ($user->subscribed()) {
    // Has active subscription
}

// Check specific subscription type
if ($user->subscribed('default')) {
    // Has active 'default' subscription
}

// Check for specific price
if ($user->subscribedToPrice('price_premium')) {
    // Subscribed to premium price
}
```

### Subscription States

```php
$subscription = $user->subscription('default');

// Active and valid
if ($subscription->valid()) {
    // Active, on trial, or in grace period
}

// Currently active (not canceled, not expired)
if ($subscription->active()) {
    // Currently active
}

// On trial period
if ($subscription->onTrial()) {
    // In trial period
    echo $subscription->trial_ends_at;
}

// Canceled (ends_at is set)
if ($subscription->canceled()) {
    // Has been canceled
}

// In grace period (canceled but still active)
if ($subscription->onGracePeriod()) {
    // Canceled but grace period hasn't ended
    echo $subscription->ends_at;
}

// Completely ended
if ($subscription->ended()) {
    // No longer active
}

// Recurring (not on trial, not canceled)
if ($subscription->recurring()) {
    // Will renew automatically
}
```

### Other States

```php
// Payment failed
if ($subscription->pastDue()) {
    // Payment failed, needs attention
}

// Incomplete (initial payment pending)
if ($subscription->incomplete()) {
    // Waiting for first payment
}

// Has any payment issues
if ($subscription->hasIncompletePayment()) {
    // Past due or incomplete
}
```

## Managing Subscriptions

The canonical way to cancel a subscription is via the `CancelChipSubscription` Action.
All `$subscription->cancel()` and `$subscription->cancelNow()` calls delegate to it internally.

```php
use AIArmada\CashierChip\Features\Subscriptions\Actions\CancelChipSubscription;

// Cancel immediately
CancelChipSubscription::run($subscription);

// Mark a subscription as past due
CancelChipSubscription::make()->markPastDue($subscription, 'Payment declined');
```

### Cancel at Period End

```php
// Cancel at end of billing period
$subscription->cancel();

// User still has access until ends_at
if ($subscription->onGracePeriod()) {
    echo "Access until: " . $subscription->ends_at->format('M d, Y');
}
```

### Cancel Immediately

```php
// Cancel immediately (no grace period)
$subscription->cancelNow();
```

### Cancel at Specific Time

```php
// Cancel at a specific date
$subscription->cancelAt(now()->addDays(7));
```

### Resume Canceled Subscription

```php
// Resume if still in grace period
if ($subscription->onGracePeriod()) {
    $subscription->resume();
}
```

## Changing Plans

### Swap Price

```php
// Swap to a different price
$subscription->swap('price_yearly');

// Swap to multiple prices
$subscription->swap([
    'price_base',
    'price_addon' => ['quantity' => 2],
]);

// Override unit amounts explicitly (otherwise the existing per-price amounts carry over)
$subscription->swap(['price_new' => ['unit_amount' => 1500]]);
$subscription->swap('price_new', ['unit_amount' => 1500]);
```

### Change Quantity

```php
// Set specific quantity
$subscription->updateQuantity(5);

// Increment
$subscription->incrementQuantity();
$subscription->incrementQuantity(3);

// Decrement
$subscription->decrementQuantity();
$subscription->decrementQuantity(2);
```

## Subscription Items

For subscriptions with multiple line items:

```php
// Check if has multiple prices
if ($subscription->hasMultiplePrices()) {
    // Has multiple items
}

// Get specific item
$item = $subscription->findItemOrFail('price_addon');

// Update item quantity
$item->updateQuantity(3);

// Swap item price
$item->swap('price_addon_v2');
```

## Trial Management

### Check Trial Status

```php
if ($subscription->onTrial()) {
    $daysRemaining = now()->diffInDays($subscription->trial_ends_at);
    echo "Trial ends in {$daysRemaining} days";
}

if ($subscription->hasExpiredTrial()) {
    // Trial has ended
}
```

### Extend Trial

```php
// Extend trial period
$subscription->extendTrial(now()->addDays(7));
```

### Skip Trial

```php
// Skip trial when creating
$subscription = $user->newSubscription('default', 'price_monthly')
    ->skipTrial()
    ->create();

// End trial on existing subscription
$subscription->endTrial();
```

## Multiple Subscriptions

Users can have multiple subscription types:

```php
// Create different subscription types
$user->newSubscription('default', 'price_monthly')->create();
$user->newSubscription('swimming', 'price_swimming_monthly')->create();
$user->newSubscription('parking', 'price_parking_monthly')->create();

// Check specific subscriptions
if ($user->subscribed('swimming')) {
    // Has swimming access
}

// Get all subscriptions
$subscriptions = $user->subscriptions;
```

## Billing Dates

```php
$subscription = $user->subscription('default');

// Current period start
$start = $subscription->currentPeriodStart();

// Current period end (next billing date)
$end = $subscription->currentPeriodEnd();

// Next billing date
echo $subscription->next_billing_at->format('M d, Y');
```

## Charging Subscriptions

Renewals run from the package's console command, scheduled by your app:

```php
// routes/console.php (Laravel 11+) or app/Console/Kernel.php
$schedule->command('cashier-chip:renew-subscriptions')->hourly()->withoutOverlapping();
```

Or manually:

```bash
php artisan cashier-chip:renew-subscriptions --dry-run
php artisan cashier-chip:renew-subscriptions --grace-hours=2
```

To charge a specific subscription directly (bypassing the claim/lease/idempotency path), use the
model helper:

```php
// Charge the current renewal amount
$payment = $subscription->charge();

// Charge an explicit amount instead
$payment = $subscription->charge(9900);
```

> **warning**
> `Subscription::charge()` throws when the amount would be derived from items with unknown
> (i.e. `null`) `unit_amount` values. See [Unknown Prices Fail Closed](#unknown-prices-fail-closed).

## Unknown Prices Fail Closed

A `null` item `unit_amount` means the price is *unknown*, not free. Display and reporting paths (`calculateSubscriptionAmount()`, `renewalAmount()`) coerce unknown prices to zero so totals stay total-tolerant — but every money-movement decision point refuses to act on them:

- `Subscription::charge()` throws when the amount is derived from items with unknown prices. Pass an explicit amount only when you have priced the charge yourself.
- `SubscriptionBuilder::checkout()` and `CreateChipSubscription` throw instead of starting a subscription with unknown item prices.
- Renewal attempts with unknown prices fail with `INVALID_RENEWAL_AMOUNT` and move the subscription to Past Due instead of renewing for free or undercharging.
- `Subscription::applyCoupon()` throws, since the discount would compute against a coerced base.

An explicit `0` `unit_amount` is genuinely free and renews without payment (see Renewal idempotency above). If a charge fails with an unknown-price error, set `unit_amount` on every subscription item and retry.

## Subscription Events

```php
use AIArmada\CashierChip\Events\SubscriptionCreated;
use AIArmada\CashierChip\Events\SubscriptionCanceled;
use AIArmada\CashierChip\Events\SubscriptionResumed;
use AIArmada\CashierChip\Events\SubscriptionUpdated;
use AIArmada\CashierChip\Events\SubscriptionRenewed;
use AIArmada\CashierChip\Events\SubscriptionRenewalFailed;

protected $listen = [
    SubscriptionCreated::class => [
        SendWelcomeEmail::class,
    ],
    SubscriptionRenewalFailed::class => [
        NotifyPaymentFailure::class,
    ],
];
```

There is no `SubscriptionPaymentFailed` event — renewal failures dispatch
`SubscriptionRenewalFailed`, and inbound CHIP payment failures dispatch
`AIArmada\CashierChip\Events\PaymentFailed` and move an active subscription to Past Due. A failed
initial checkout keeps the subscription `Incomplete` until a paid webhook retry settles it.

## Scopes

Query subscriptions efficiently:

```php
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;

// Active subscriptions
$active = Subscription::active()->get();

// Canceled subscriptions
$canceled = Subscription::canceled()->get();

// On trial
$trialing = Subscription::onTrial()->get();

// Past due
$pastDue = Subscription::pastDue()->get();

// Ended (completely finished)
$ended = Subscription::ended()->get();
```

## Database Schema

Polymorphic `billable_id` and `subject_id` columns follow
`commerce-support.database.morph_key_type` (`uuid` by default, or ULID / bigint); owner columns
remain UUID. See [Identifier contract](03-configuration.md#identifier-contract).

### cashier_chip_subscriptions

| Column | Type | Description |
|--------|------|-------------|
| `id` | uuid | Primary key |
| `billable_type` | string | Morph type for the billable model |
| `billable_id` | uuid / char(26) / bigint | Morph key for the billable model, following `commerce-support.database.morph_key_type` |
| `type` | string | Subscription type name |
| `chip_id` | string | Local subscription ID |
| `chip_status` | string | Status (active, canceled, etc.) |
| `chip_price` | string | Price identifier |
| `quantity` | int | Quantity |
| `trial_ends_at` | timestamp | Trial end date |
| `ends_at` | timestamp | Cancellation date |
| `next_billing_at` | timestamp | Next charge date |
| `billing_interval` | string | Interval (day, week, month, year) |
| `billing_interval_count` | int | Interval multiplier (default 1) |
| `recurring_token` | text nullable | Payment method (encrypted at rest and hidden from default model serialization) |

### cashier_chip_subscription_items

| Column | Type | Description |
|--------|------|-------------|
| `id` | uuid | Primary key |
| `subscription_id` | uuid | Foreign key |
| `chip_id` | string | Item ID |
| `chip_product` | string | Product identifier |
| `chip_price` | string | Price identifier |
| `quantity` | int | Quantity |
| `unit_amount` | int | Unit price in cents |

### cashier_chip_renewal_attempts

| Column | Type | Description |
|--------|------|-------------|
| `id` | uuid | Primary key |
| `subscription_id` | uuid | Parent subscription identifier |
| `status` | string | Renewal state |
| `amount_minor` | int | Amount claimed in minor currency units |
| `period_key` | string nullable | Billing-period idempotency key (unique per subscription) |
| `purchase_id` | string nullable | CHIP purchase id; also the webhook dedup key |
| `last_error_code` | string nullable | e.g. `CLAIM_EXPIRED`, `INVALID_RENEWAL_AMOUNT` |
| `owner_type` | string nullable | Owner scope morph type |
| `owner_id` | uuid nullable | Owner scope morph key |
| `lease_expires_at` | timestamp nullable | Claim lease expiry |
| `completed_at` | timestamp nullable | Completion time |

### cashier_chip_processed_purchases

| Column | Type | Description |
|--------|------|-------------|
| `id` | uuid | Primary key |
| `owner_type` | string nullable | Owner scope morph type when multitenancy is enabled |
| `owner_id` | uuid nullable | Owner scope morph key when multitenancy is enabled |
| `billable_type` | string | Morph type for the billable model |
| `billable_id` | uuid / char(26) / bigint | Morph key for the billable model, following `commerce-support.database.morph_key_type` |
| `purchase_id` | string | CHIP purchase ID |
| `event` | string | Webhook event marker (`payment_succeeded`, `payment_failed`) |
| `amount_minor` | int | Purchase amount in minor currency units |
| `processed_at` | timestamp nullable | Processing completion time |
| `created_at` | timestamp | Creation time |
| `updated_at` | timestamp | Last update time |

The `(purchase_id, event)` pair is unique, preventing duplicate webhook side effects across
retries and concurrent deliveries. The table backs the durable marker used by
`SyncChipPurchaseStatus` for all CHIP purchases, including one-off payments, failed payments,
checkout activation, and renewals.

### chip_customers

| Column | Type | Description |
|--------|------|-------------|
| `id` | uuid | Primary key |
| `subject_type` | string | Morph type for the local billable subject |
| `subject_id` | uuid / char(26) / bigint | Morph key for the local billable subject, following `commerce-support.database.morph_key_type` |
| `chip_customer_id` | string | Remote CHIP customer ID |
| `owner_type` | string nullable | Owner scope morph type when multitenancy is enabled |
| `owner_id` | uuid nullable | Owner scope morph key when multitenancy is enabled |
| `metadata` | json nullable | Bridge metadata |

This table is owned by `aiarmada/chip`; Cashier CHIP uses it through the CHIP customer directory.

### cashier_chip_payment_methods

| Column | Type | Description |
|--------|------|-------------|
| `id` | uuid | Primary key |
| `billable_type` | string | Morph type for the billable model |
| `billable_id` | uuid / char(26) / bigint | Morph key for the billable model, following `commerce-support.database.morph_key_type` |
| `recurring_token` | string | Stored CHIP recurring token |
| `brand` | string nullable | Card brand / payment method brand |
| `type` | string nullable | Payment method type |
| `last_four` | string nullable | Last four digits |
| `is_default` | bool | Whether this is the default payment method |
| `metadata` | json nullable | Additional payment-method metadata |
