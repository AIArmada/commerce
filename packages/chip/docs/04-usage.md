---
title: Usage
---

# Usage Guide

## Payment Gateway (Recommended)

The `ChipGateway` implements the universal `PaymentGatewayInterface`, allowing CHIP to work interchangeably with other gateways (Stripe, PayPal, etc.):

```php
use AIArmada\Chip\Gateways\ChipGateway;
use AIArmada\CommerceSupport\Contracts\Payment\PaymentGatewayInterface;

// Inject via interface for easy gateway switching
$gateway = app(PaymentGatewayInterface::class);

$payment = $gateway->createPayment($cart, $customer, [
    'success_url' => route('checkout.success'),
    'failure_url' => route('checkout.failed'),
]);

return redirect($payment->getCheckoutUrl());
```

### Gateway Features

```php
// Check supported features
$gateway->supports('refunds');         // true
$gateway->supports('partial_refunds'); // true
$gateway->supports('pre_authorization'); // true
$gateway->supports('webhooks');        // true

// Get payment methods
$methods = $gateway->getPaymentMethods(['currency' => 'MYR']);

// Refund a payment
$payment = $gateway->refundPayment($paymentId, Money::MYR(5000));

// Capture pre-authorized payment
$payment = $gateway->capturePayment($paymentId);
```

## CHIP Collect Facade

The `Chip` facade provides direct access to the Collect API.

### Create a Purchase (Fluent Builder)

```php
use AIArmada\Chip\Facades\Chip;

$purchase = Chip::purchase()
    ->currency('MYR')
    // Customer details
    ->customer('customer@example.com', 'John Doe', '+60123456789')
    
    // Products (amounts in cents)
    ->addProductCents('Premium Plan', 9900, quantity: 1)
    ->addProductCents('Setup Fee', 2500, quantity: 1, taxPercent: 6.0)
    
    // Or use Money objects for type safety
    ->addProductMoney('Add-on', Money::MYR(1500))
    
    // Redirects
    ->successUrl(route('payment.success'))
    ->failureUrl(route('payment.failed'))
    ->cancelUrl(route('payment.cancelled'))
    
    // Optional settings
    ->reference('ORD-2024-001')
    // The reference is also the replay key when a cache store is configured.
    ->sendReceipt(true)
    ->notes('Thank you for your purchase!')
    
    // Create the purchase
    ->create();

// Redirect to CHIP checkout
return redirect($purchase->checkout_url);
```

For a purchase without a stable reference, use an explicit replay key:

```php
$purchase = Chip::purchase()
    ->idempotencyKey('checkout-session-123')
    ->reference('ORD-2024-001')
    ->currency('MYR')
    ->addProductCents('Premium Plan', 9900)
    ->email('customer@example.com')
    ->create();
```

### Create from Cart/Order (Checkoutable Interface)

```php
use AIArmada\Chip\Facades\Chip;

// Any model implementing CheckoutableInterface
$purchase = Chip::purchase()
    ->fromCheckoutable($cart)
    ->fromCustomer($user)
    ->successUrl(route('checkout.success'))
    ->create();
```

### Pre-Authorization Flow

```php
// Create pre-authorized purchase (hold funds without charging)
$purchase = Chip::purchase()
    ->customer('customer@example.com')
    ->currency('MYR')
    ->addProductCents('Reservation', 50000)
    ->preAuthorize(true)
    ->create();

// Later: capture the authorized amount
$captured = Chip::capturePurchase($purchase->id);

// Or release without charging
$released = Chip::releasePurchase($purchase->id);
```

### Refunds

```php
use AIArmada\Chip\Data\PaymentData;
use AIArmada\Chip\Data\PurchaseData;

// Full refund
$refund = Chip::refundPurchase($purchaseId);

// Partial refund (amount in cents)
$refund = Chip::refundPurchase($purchaseId, 5000); // RM 50.00

if ($refund instanceof PaymentData) {
    // Refund completed immediately.
    $amount = $refund->getAmountInCents();
}

if ($refund instanceof PurchaseData && $refund->status === 'pending_refund') {
    // Wait for the payment.refunded webhook.
}
```

CHIP returns a `PaymentData` object for completed refunds, but may return a `PurchaseData` object with `status = pending_refund` while the acquirer is still processing the refund.

Every `refund()` and `capture()` call reaches the CHIP API: repeat mutations are never replayed from cache, so two genuine same-amount partial refunds both execute. Naturally idempotent operations (`cancel`, `release`, `markAsPaid`, `resendInvoice`, `deleteRecurringToken`, recurring-token `charge` retries) are still deduplicated through the mutation cache.

### Client Management

```php
// Create a client
$client = Chip::createClient([
    'email' => 'customer@example.com',
    'full_name' => 'John Doe',
    'phone' => '+60123456789',
]);

// Retrieve the client later
$storedClient = Chip::getClient($client->id);

// List the client's recurring tokens
$recurringTokens = Chip::listClientRecurringTokens($client->id);
```

### Customer Directory

Billing packages can use the CHIP customer directory to link any local billable model to a CHIP client ID:

```php
use AIArmada\Chip\Contracts\ChipCustomerDirectoryInterface;

$directory = app(ChipCustomerDirectoryInterface::class);

$subject = new \AIArmada\CommerceSupport\Data\RecordReference($user->getMorphClass(), (string) $user->getKey());
$link = $directory->link($subject, $client->id, [
    'source' => 'checkout',
]);

$chipCustomerId = $directory->getChipCustomerId($subject);
```

The directory stores links in `chip_customers` and applies owner scoping through `commerce-support` when CHIP owner mode is enabled. The `subject_id` column follows `commerce-support.database.morph_key_type` (`uuid` by default, or ULID / bigint); owner columns remain UUID.

### Account Information

```php
// Get account balance
$balance = Chip::getAccountBalance();

// Get turnover report (from/to are Unix timestamps; exactly one currency)
$turnover = Chip::getAccountTurnover([
    'from' => strtotime('2024-01-01'),
    'to' => strtotime('2024-12-31'),
    'currency' => 'MYR',
]);

// List company statements
$statements = Chip::listCompanyStatements();

// Schedule a company statement (format must be csv or xlsx when given;
// from/to are Unix timestamps; currency is required)
$statement = Chip::scheduleCompanyStatement(
    ['format' => 'csv', 'timezone' => 'UTC'],
    ['from' => strtotime('2024-01-01'), 'to' => strtotime('2024-12-31'), 'currency' => 'MYR'],
);

// Company public key (PEM) for verifying success callbacks
$publicKey = Chip::getPublicKey();
```

Use the PEM with [signature verification](09-webhooks.md#signature-verification).

## CHIP Send Facade (Payouts)

The `ChipSend` facade handles disbursements and payouts.

### Create Bank Account

```php
use AIArmada\Chip\Facades\ChipSend;

$bankAccount = ChipSend::createBankAccount(
    bankCode: 'MBBEMYKL', // Maybank
    accountNumber: '1234567890',
    accountHolderName: 'John Doe',
    reference: 'vendor-001'
);
```

### Create Payout

```php
$instruction = ChipSend::createSendInstruction(
    amountInCents: 10000,        // RM 100.00
    recipientBankAccountId: $bankAccount->id,
    description: 'Affiliate Payout',
    reference: 'PAY-2024-001',
    email: 'recipient@example.com',
    sendRecipientReceipt: true,
);

// Track status
$status = $instruction->state; // received, enquiring, executing, reviewing, accepted, completed, rejected, deleted
```

### Manage Payouts

```php
// List all payouts
$payouts = ChipSend::listSendInstructions();

// Get specific payout
$payout = ChipSend::getSendInstruction($id);

// Delete an unprocessed payout
ChipSend::deleteSendInstruction($id);
```

## Webhooks

### Listen to Events

Register listeners in your `EventServiceProvider`:

```php
use AIArmada\Chip\Events\PurchasePaid;
use AIArmada\Chip\Events\PurchaseCancelled;
use AIArmada\Chip\Events\PaymentRefunded;

protected $listen = [
    PurchasePaid::class => [
        CompleteOrder::class,
        SendConfirmationEmail::class,
    ],
    PurchaseCancelled::class => [
        ReleaseInventory::class,
    ],
    PaymentRefunded::class => [
        ProcessRefund::class,
    ],
];
```

### Event Listener Example

```php
use AIArmada\Chip\Events\PurchasePaid;

class CompleteOrder
{
    public function handle(PurchasePaid $event): void
    {
        $purchase = $event->purchase; // PurchaseData object
        $payload = $event->payload;   // Raw webhook payload
        
        // Find your order by reference
        $order = Order::where('reference', $purchase->reference)->first();
        
        // Update order status
        $order->update([
            'status' => 'paid',
            'paid_at' => $purchase->payment?->getPaidAt(),
            'chip_purchase_id' => $purchase->id,
        ]);
        
        // Trigger fulfillment...
    }
}
```

### All Available Events

**Purchase Events:**
- `PurchaseCreated` - Purchase was created
- `PurchasePaid` - Payment successful
- `PurchasePaymentFailure` - Payment failed
- `PurchaseCancelled` - Purchase cancelled
- `PurchaseHold` - Funds on hold (pre-auth)
- `PurchaseCaptured` - Pre-auth captured
- `PurchaseReleased` - Pre-auth released
- `PurchasePreauthorized` - Pre-authorization complete

**Refund Events:**
- `PurchasePendingRefund` - Refund initiated
- `PaymentRefunded` - Refund completed

**Payout Events:**
- `PayoutPending` - Payout processing
- `PayoutSuccess` - Payout completed
- `PayoutFailed` - Payout failed

A registered webhook with `all_events: true` receives every event type — `WebhookData::handlesEvent($type)` returns true regardless of the `events` list. Omit it (default `false`) to subscribe to listed events only.

### Webhook envelope contract

Every Collect webhook dispatches the generic `WebhookReceived` envelope first, then the typed purchase/payout event. Prefer the typed events; use the envelope only for raw routing. No consumer in `packages/customers` subscribes yet.

```php
use AIArmada\Chip\Events\WebhookReceived;

final class LogChipWebhook
{
    public function handle(WebhookReceived $event): void
    {
        $event->eventType; // e.g. 'purchase.paid'
        $event->purchase;  // ?PurchaseData
        $event->payment;   // ?PaymentData (payment.* only)
        $event->payout;    // ?PayoutData (payout webhooks only)

        if ($event->isPurchaseEvent()) {
            // Defer to the typed PurchaseEvent below.
        }
    }
}
```

All typed purchase events extend abstract `AIArmada\Chip\Events\PurchaseEvent` (`$purchase` + `$payload`, `fromPayload()`, `eventType()`, and `getReference()` / `getPurchaseId()` / `getAmount()` / `getCurrency()` accessors).

### Purchase status, totals, and idempotency

Canonical statuses live in `AIArmada\Chip\Contracts\PurchaseStatus` (`paid`, `cleared`, `settled` are success; `pending_refund` is still processing — wait for `payment.refunded`). When mapping webhooks, the recognized event type wins over the payload status (`ChipPaymentStatusMapper::mapWebhook()`).

Currency must be a three-letter ISO 4217 code, amounts are integer minor units, and quantities are finite numerics zero or greater, below 2^53, with at most 4 decimal places. The upper bound is a local safety limit, not a proven server maximum. The sandbox accepted a zero-quantity line in a nonzero purchase and `"1.5000"`; exponent, padded, and plus-prefixed spellings had no field errors in a mixed request that failed on a 5-decimal line (`max_decimal_places`). The client trims numeric strings and stringifies floats before emission. Line totals follow the server formula — a single half-up round per line of `(price × quantity − discount) × (1 + tax/100)` in minor units, sandbox-proven (100 x 1.555 + 100 x 1.555 totals 312). Discount is per-line: a 100/1-discount/3 line totals 299, and a discount above the unit price is accepted up to the line gross — beyond it the server 400s `product_subtotal_negative`, mirrored locally. Tax applies to the net line (0–100 with at most 5 digits and 2 decimal places — server 400s `max_digits`/`max_decimal_places` beyond that, mirrored locally), and `total_price_override` is final even with tax. Subtotal/total overrides must reconcile (`subtotal - discount + tax === total`) or creation throws `ChipValidationException`.

`AIArmada\Chip\Features\Collect\Persistence\PurchaseIdempotencyLedger` fails closed: replaying a key with a different payload fingerprint throws, and a key reserved without a recorded response throws until reconciled, even after the reservation TTL expires. Reserving requires an explicit owner context when `chip.owner.enabled` is set. A unique database index on the hashed owner, brand and idempotency key prevents concurrent duplicate reservations, including when no shared cache lock is available.

When the provider response is recorded, the ledger row is promoted to the provider purchase ID so there is one visible purchase row. If a webhook created that provider row first, the ledger adopts it and removes the reservation stub. Webhooks therefore look up purchases by primary key, not by a JSON metadata expression.

Breaking change: `purchase.total` is rejected on the create path. It was previously accepted when no `total_override` was set; now any create payload containing it throws `ChipValidationException` (`purchase.total is server-calculated; use total_override.`). The response field is unchanged — CHIP still calculates and returns `purchase.total`.

- To pin the total, send all four overrides (`subtotal_override`, `total_discount_override`, `total_tax_override`, `total_override`); they must reconcile or creation throws. The line-item subtotal honors per-product `total_price_override` (used as-is, not multiplied by quantity) and rejects negative overrides.
- WARNING: `->discount()` alone is a silent no-op. `total_discount_override` is visual-only — CHIP calculates `total` from `products`, so the field never changes the amount charged. The local total checks only run when `total_override` is also present; without it, a lone discount neither throws nor reduces anything. Conversely, `total_override` without the other three overrides throws `ChipValidationException`. Amounts of zero or less write nothing either.
- Keyless checkout derivation is frozen: retries of checkouts created before this change still dedupe under their original derived key.
- Retries of pre-change entries stored with `total` plus overrides still dedupe under the same key. Entries stored with `total` but without overrides cannot be retried under the same key (both the old and the cleaned payload throw loudly, never double-post): drop `total`, retry with a new idempotency key, and reconcile the original purchase via retrieve.
- Whenever a key is resolved — explicit argument, `idempotency_key` payload field, `reference` fallback, or the checkout fingerprint default — the request carries it as an `Idempotency-Key` header. Keyless requests send no header. Purchase mutations accept an optional caller-supplied key the same way; statement and client operations take no key.
- Subscription leaves forward `$data['reference']` verbatim as the key when no explicit key is passed; monthly subscriptions derive `{reference}-initial` / `{reference}-subscription` child keys. Invoices accept `idempotency_key` in `$options` (no-op when omitted). The checkout-builder path stays keyless by design.
- Retry with the SAME key: the local ledger fails closed (same key + different payload throws instead of double-posting). The header is sent opportunistically — a 2026-09-29 sandbox probe proved the server ignores `Idempotency-Key` for purchase creation (identical replay under one key created a second purchase), so the ledger is the guarantee. Other mutation endpoints were not replay-probed.
- `country` / `shipping_country` are deliberately NOT length-capped locally even though the spec says `maxLength: 2`: live probes show the server accepts full names (`"Malaysia"` → stored `"MY"`, `"United States of America"` → `"US"`) and rejects unknown values with `invalid_choice`, so length is not the server's rule. Prefer sending ISO alpha-2 codes (the checkout path does this by construction).
- `debt` on responses (`PurchaseDetailsData::$debt`, a Money object) is the invoice-total adjustment CHIP applied. Request-side `debt` (`->debt()`, any sign) is added to or subtracted from the invoice total.

Breaking change: a server `429 Too Many Requests` response now throws `ChipRateLimitException` (a `RuntimeException`) instead of `ChipApiException`. A `catch (ChipApiException $e)` around create/refund/charge no longer catches rate limiting. Migrate it to:

```php
use AIArmada\Chip\Exceptions\ChipApiException;
use AIArmada\Chip\Exceptions\ChipRateLimitException;

try {
    $purchase = Chip::purchase()->customer($email)->currency('MYR')->create();
} catch (ChipRateLimitException $e) {
    $retryAfterSeconds = $e->getRetryAfter(); // from Retry-After, or 60
} catch (ChipApiException $e) {
    // ...
}
```

HTTP-date `Retry-After` values require the weekday to match the date; a mismatched weekday falls back to 60 like any malformed value. Two-digit RFC 850 years are the exception: a weekday matching either the rule-resolved century or the tentative current-century date is accepted.

### Errors

Three exception types: `ChipValidationException` for local validation (bad payload, unreconciled overrides) plus server 400s on the Send path, `ChipApiException` for API failures, and `ChipRateLimitException` (a `RuntimeException`) for server 429s — catch it separately, as above.

`ChipApiException` message precedence on the live clients: top-level `message`, then `error`, then CHIP's `__all__` payload, else `API request failed with status {code}`. `__all__` parses in three forms — object (`{"message", "code"}`), first-of-list, or bare message-only string. All 11 live errors sampled (2026-09-29 sandbox) carried lists; the spec's object example (:1269) is accepted but unconfirmed. The extracted `code` merges into the error data only when no top-level code is present on the Collect path (Send 400s throw before the merge). Scalar bodies (proxy text, numeric codes) degrade gracefully: a non-blank string becomes the message, anything else behaves like an empty body.

## Testing

### Webhook Simulation

```php
use AIArmada\Chip\Testing\SimulatesWebhooks;

class PaymentTest extends TestCase
{
    use SimulatesWebhooks;
    
    public function test_handles_paid_webhook(): void
    {
        // Disable signature verification for testing
        $this->withoutWebhookSignatureVerification();
        
        // Fake events
        $this->fakeWebhookEvents([PurchasePaid::class]);
        
        // Simulate webhook
        $this->simulatePaidWebhook()
            ->with(['reference' => 'ORD-001'])
            ->dispatch();
        
        // Assert event was dispatched
        $this->assertWebhookDispatched(PurchasePaid::class);
    }
}
```

## Actions

The package provides reusable action classes for common orchestration workflows.

### DispatchChipWebhookAction

Dispatches a CHIP webhook event through the webhook router with optional owner scoping:

```php
use AIArmada\Chip\Actions\DispatchChipWebhookAction;
use App\Models\Tenant;

$result = app(DispatchChipWebhookAction::class)->execute(
    event: 'purchase.paid',
    payload: ['id' => 'purchase_abc123', 'status' => 'paid'],
    owner: $tenant, // optional; resolved from payload when omitted
);

$result->isHandled(); // true if the event was routed to a handler
$result->isSkipped(); // true if no handler matched
$result->isFailed();  // true if routing threw
$result->isSuccess(); // handled or skipped
```

When an `owner` model is provided, the webhook envelope is enriched with owner context before routing, and the handler runs inside `OwnerContext::withOwner()`. When omitted, the action attempts to resolve the owner from the enriched payload's brand-to-owner map.

### CHIP Send webhook event

CHIP Send deliveries use a separate route and signature scheme. After SHA-512 RSA verification, the package dispatches `SendWebhookReceived` with the raw JSON object:

```php
use AIArmada\Chip\Events\SendWebhookReceived;

final class HandleSendWebhook
{
    public function handle(SendWebhookReceived $event): void
    {
        $payload = $event->payload;

        // Interpret the payload according to the configured Send event hook.
    }
}
```

The package does not invent a status-to-event mapping for Send. CHIP Send supplies the resource payload and the configured hook category; applications decide how to persist or act on it.

### SyncChipRecordsFromApiAction

Syncs CHIP purchase records from the remote API into local storage. It emits the normal CHIP payload/event seam for downstream integrations; it does not link checkout customers itself:

```php
use AIArmada\Chip\Features\Collect\Actions\SyncChipRecordsFromApiAction;

$summary = app(SyncChipRecordsFromApiAction::class)->handle(
    purchaseIds: ['purchase_abc123', 'purchase_def456'],
    dryRun: true,
    overwriteExisting: false,
    statuses: ['paid', 'refunded'],
    onProgress: fn () => dump('processed one'),
);

// $summary = ['processed' => 2, 'synced' => 0, 'skipped' => 2, 'failed' => 0, 'errors' => []]
```

Use `dryRun: true` to preview which purchases would be synced. Use `overwriteExisting: true` to re-sync purchases already stored locally (required for backfill scenarios). Downstream checkout or customer integrations should subscribe to the stable CHIP webhook events if they need to link records.

When owner scoping is enabled, pass `owner:` (or `--owner-type` / `--owner-id` on the command) to sync under a tenant; without an owner the sync runs in explicit global context instead of failing.

## Artisan Commands

| Command | Description |
|---------|-------------|
| `chip:health [--collect] [--send]` | Check CHIP API connectivity and credentials |
| `chip:retry-webhooks [--limit=] [--dry-run]` | Retry failed webhooks |
| `chip:clean-webhooks [--days=] [--status=] [--dry-run]` | Clean old webhook records |
| `chip:sync-from-api` | Sync `chip_clients`, `chip_purchases`, and `chip_payments` from the CHIP API |
| `chip:prune-idempotency-stubs --dry-run [--limit=]` | Inspect expired unrecorded purchase reservations |
| `chip:prune-idempotency-stubs --reservation-id=ID --confirmed-not-created` | Release one expired reservation after confirming remotely that no purchase was created |

`chip:sync-from-api` accepts repeatable and scope options:

```bash
php artisan chip:sync-from-api --purchase-id=purchase_abc --purchase-id=purchase_def
php artisan chip:sync-from-api --purchase-id=purchase_abc --status=paid --status=refunded --overwrite-existing
php artisan chip:sync-from-api --purchase-id=purchase_abc --dry-run --owner-type='App\Models\Tenant' --owner-id=tenant-uuid-1
```
