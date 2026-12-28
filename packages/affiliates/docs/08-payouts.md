---
title: Payouts
---

# Payout Management

The package provides comprehensive payout management including batch processing, multiple payment methods, holds, and reconciliation.

## Payout Flow

```
Conversions → Qualified / Holding → Maturity Check → Approved / Available → Payout Created → Processing → Completed
         ↓                ↓                 ↓                    ↓               ↓
     Pending         holding_minor     available_minor       Pending        Failed / Cancelled
```

## Creating Payouts

### Using Actions (Canonical API)

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;

// Create payout from conversion IDs
$payoutId = app(PayoutAdministration::class)->create((string) $affiliate->getKey(), $conversionIds, [
    'payee_type' => $affiliate->getMorphClass(),
    'payee_id' => $affiliate->getKey(),
    'metadata' => ['note' => 'Monthly payout for January'],
]);
```

`CreatePayout` reads only `reference`, `status`, `currency`, `metadata`,
`payee_type`, `payee_id`, `scheduled_at`, `paid_at`, `owner_type`, and
`owner_id` from `$attributes`. There is no `method` or `notes` key — both are
silently ignored. The payout method is chosen later at processing time. A supplied payee must identify the same affiliate whose conversions are being reserved; the canonical affiliate morph type and ID are persisted. Substituted payees are rejected before reservation and again before provider submission or completion.

### One Legal Payer and Currency Per Payout

Every payout reserves exactly one payer-and-currency balance, so all conversions in a payout must share one legal payer and one `commission_currency`. Mixed-payer or mixed-currency sets are rejected instead of summing silently — schedule one payout per payer and currency. A `currency` attribute that disagrees with the conversions also throws.

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;

// Throws: conversions span USD and MYR.
$payoutId = app(PayoutAdministration::class)->create((string) $affiliate->getKey(), $mixedConversionIds, [
    'payee_type' => $affiliate->getMorphClass(),
    'payee_id' => $affiliate->getKey(),
]);

// Correct: group conversion IDs by accepted payer_reference and commission_currency,
// then run one payout per payer-and-currency group.
foreach ($conversionIdsByPayerAndCurrency as $ids) {
    app(PayoutAdministration::class)->create((string) $affiliate->getKey(), $ids, [
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => $affiliate->getKey(),
    ]);
}

// Update payout status
app(PayoutAdministration::class)->updateStatus($payoutId, 'completed', 'Processed successfully');
```

### Purpose Gate and Reward-Award Settlement

Payouts are commercial by default. `CreatePayout` and the shared
`AssertPayoutCompletable` gate require an affiliate with unset or `general`
purpose. Provider submission checks this gate before sending money without
recording an override completion timestamp. The gate also protects manual
status updates and provider reconciliation, so a purpose-tagged payout cannot
bypass the check through a second completion path.

Linked conversions must still be approved. For payouts backed by a balance
reservation, their count, commission total, and currency must match the
unreleased operation and payout amount. Editing payout amounts or manually
adding conversions does not change the reservation and blocks settlement.

The only exception is a payout containing exclusively `reward_award` backing
conversions, and it is controlled by the single switch
`affiliates.payouts.reward_award_settlement.enabled`. The package default is
`true` for consumers that intentionally settle reward entitlements. Set it to
`false` to close the seam, including completion of already-created
reward-award payouts. Any mixed payout containing a purchase or other
commercial conversion is subject to the normal commercial-purpose gate.

For Ilmu360, the host pins this switch off in `config/affiliates.php`; cash
referral fulfillment is also disabled in `config/referrals.php`.

### Record-only payout rows

Creating an `AffiliatePayout` model directly records a payout row only. It
does not reserve an affiliate balance, claim conversions, or synchronize
conversion status. Do not use direct model creation or manual conversion
linking to settle commission. Use `PayoutAdministration::create()` so eligibility, owner,
legal payer, currency, balance reservation, and atomic conversion claims are enforced.

Existing manually created payout rows are not rewritten or backfilled. Before
creating replacement settlements, reconcile each outstanding row with the
payment processor and affiliate balance; do not assume its amount was
reserved just because the row is pending.

## Payout Statuses

Payout status is a Spatie state (`Features\Payouts\States\PayoutStatus`); assign state classes on write:

```php
use AIArmada\Affiliates\Features\Payouts\States\CancelledPayout;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\FailedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Payouts\States\ProcessingPayout;

PendingPayout::class;     // Awaiting processing
ProcessingPayout::class;  // Currently being processed
CompletedPayout::class;   // Successfully paid
FailedPayout::class;      // Payment failed
CancelledPayout::class;   // Cancelled by admin
```

`scheduled_at` is still available on the model and used by the scheduled-payout command, but there is no separate `Scheduled` state. The `Enums\PayoutStatus` enum mirrors these cases for reads and interop.

## Payout Methods

### Configuring Methods

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutMethodAdministration;

$methods = app(PayoutMethodAdministration::class);

$paypalId = $methods->create($affiliate->id, 'paypal', [
    'email' => 'affiliate@paypal.com',
], default: true);
$methods->verify($affiliate->id, $paypalId);

$methods->create($affiliate->id, 'bank_transfer', [
    'account_name' => 'John Partner',
    'account_number' => '123456789',
    'bank_name' => 'First National Bank',
]);

$methods->create($affiliate->id, 'stripe_connect', [
    'stripe_account_id' => 'acct_1234567890',
]);
```

> **warning:**
> `is_verified` is not a column. Verification is the `verified_at` timestamp;
> `create()` would drop an `is_verified` key silently.

### Available Method Types

```php
use AIArmada\Affiliates\Enums\PayoutMethodType;

PayoutMethodType::Manual;        // 'manual'
PayoutMethodType::BankTransfer;  // 'bank_transfer'
PayoutMethodType::PayPal;        // 'paypal'
PayoutMethodType::StripeConnect; // 'stripe_connect'
PayoutMethodType::Wise;          // 'wise'
PayoutMethodType::Payoneer;      // 'payoneer'
PayoutMethodType::Check;         // 'check'
PayoutMethodType::Wire;          // 'wire'
PayoutMethodType::Crypto;        // 'crypto'
```

There is no `Stripe` case; use `StripeConnect`. Both
`PayoutMethodType::Manual` and the string `manual` resolve through
`PayoutProcessorFactory` to `ManualPayoutProcessor`.

Default method changes are blocked while a provider operation is submitting, unknown or submitted. Resolve that operation first. Provider details are validated and encrypted; changing the destination clears verification.

## Payout Holds

Place temporary holds on affiliate payouts:

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutHoldAdministration;

$holds = app(PayoutHoldAdministration::class);
$holdId = $holds->place(
    (string) $affiliate->getKey(),
    'Fraud investigation pending',
    notes: 'Ticket FR-42',
    expiresAt: now()->addDays(30)->toImmutable(),
    placedBy: '11111111-1111-4111-8111-000000000001',
);

$holds->release((string) $affiliate->getKey(), $holdId, 'Investigation complete, no issues found');

$hasHolds = app(\AIArmada\Affiliates\Features\Payouts\Api\PayoutHoldReader::class)->hasActive((string) $affiliate->getKey());
```

> **warning:**
> An active hold blocks scheduled and manual reservations, provider submission, and completion until released or expired. A disabled-affiliate override does not bypass a hold.
>
> A hold is a gate, not an amount. `amount_minor` and `held_at` are not
> columns and would be silently dropped. Use `expires_at` for the hold
> deadline and `notes` for the release note.

## Maturity Period

Conversions must mature before payout eligibility:

### Using Actions (Canonical API)

```php
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;

// Promote all qualified conversions that have reached maturity
$results = app(ConversionMaturity::class)->process();

// Mature a specific conversion (returns bool)
$matured = app(ConversionMaturity::class)->mature($conversionId);
```

Configure in `config/affiliates.php`:

```php
'payouts' => [
    'maturity_days' => 30, // Days before commission is payable
],
```

## Balance Management

Balances are partitioned by affiliate, legal payer and currency. Conversion accounting routes every approved commission into the balance matching its accepted payer reference and `commission_currency`, creating the row on first use. Totals across different payers are reporting only.

```php
use AIArmada\Affiliates\Features\Conversions\Api\BalanceReader;

$reader = app(BalanceReader::class);

// All payer-and-currency balances for the affiliate.
$balances = $reader->forAffiliate((string) $affiliate->getKey());

// Read USD for the explicitly approved legal payer.
$balance = $reader->find((string) $affiliate->getKey(), 'USD', $payerReference);

// Available for withdrawal
$available = $balance?->availableMinor; // In cents

// On hold (maturity, fraud review)
$holding = $balance?->holdingMinor;

// Total lifetime earnings
$lifetime = $balance?->lifetimeEarningsMinor;

// Combined holding + available balance
$total = $balance === null ? null : \AIArmada\CommerceSupport\Support\MoneyNormalizer::addMinor($balance->holdingMinor, $balance->availableMinor);

// True when available balance meets the minimum payout threshold
$canRequestPayout = $balance?->canRequestPayout() ?? false;
```

The current maturity flow uses `holding_minor` for pre-payout commission state. There is no separate `pending_minor` balance field in the current model.

## Processing Payouts

### PayPal Integration

```php
// Configure in config/affiliates.php
'payouts' => [
    'paypal' => [
        'client_id' => env('AFFILIATES_PAYPAL_CLIENT_ID'),
        'client_secret' => env('AFFILIATES_PAYPAL_CLIENT_SECRET'),
        'sandbox' => env('AFFILIATES_PAYPAL_SANDBOX', true),
    ],
],
```

### Stripe Integration

```php
'payouts' => [
    'stripe' => [
        'secret_key' => env('AFFILIATES_STRIPE_SECRET_KEY'),
    ],
],
```

### Processing payouts

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAdministration;

$result = app(PayoutAdministration::class)->process($payoutId);
```

The action claims the payout, validates eligibility, constructs an immutable
provider request, and persists the result only while its lease is current.
Provider drivers accept `PayoutRequest` and return `PayoutResult` or
`PayoutStatusResult`; they do not read or write Eloquent models.

`AffiliatePayout` has no `method` column — resolve the method from the
affiliate's default payout method through `PayoutMethodReader`. `PayoutResult` exposes
`isSuccess()` / `isPending()` / `isUnknown()` and `getStatus()`; there is no
`isSuccessful()` or `getTransactionId()`.

> [!WARNING]
> Never complete a payout with a direct status write (`$payout->update(['status' => ...])`): it bypasses the completion eligibility gate, the Approved-only conversion sync, the payout event, and the operation sync — leaving conversions linked-but-approved against a payout that reported the money as sent. Always complete through `app(PayoutAdministration::class)->updateStatus($payoutId, 'completed', ...)` (or `app(PayoutAdministration::class)->process($payoutId)` for the full claim/processor flow).

## Payout Events

Payout actions record events in the payout transaction. Read the latest owner-scoped history as immutable records:

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutEventHistory;

$events = app(PayoutEventHistory::class)->forPayout($payoutId, limit: 100);
```

> **warning:**
> There is no `event_type` column; the transition is recorded as
> `from_status` / `to_status`. An `event_type` key would be dropped silently.

## Reconciliation

Reconcile payouts with external payment data:

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliationQueries;

$service = app(PayoutReconciliationQueries::class);

// Get payouts still needing reconciliation
$pending = $service->payoutIdsNeedingReconciliation();

// Reconcile with a provider status string
$changed = app(\AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliation::class)->reconcile($payoutId, 'paid', [
    'reference' => 'TXN-456',
    'status' => 'settled',
]);
```

Provider statuses map case-insensitively: `completed`/`paid`/`success`/`succeeded` → completed, `failed`/`declined`/`rejected`/`error` → failed, `pending`/`created` → pending, `processing`/`in_progress` → processing, `cancelled`/`canceled` → cancelled. Unknown strings return `false` without touching the payout.

Reconciliation is guarded by the payout state machine: the payout row and its operation are locked, and only declared transitions run — stale or out-of-order provider events (including ones targeting terminal payouts) are ignored rather than forced, so a `Completed` payout can never be resurrected to `Failed`. An operation with an active processing lease (`submitting`, `submitted`, `unknown`, or `reversing`) is left to its worker and returns `false`; the reconciliation queue applies the same exclusion. On completion the linked conversions sync to `Paid`; on failure or cancellation reserved funds are released in the same transaction and conversions detach back to `Approved`. The boolean return tells you whether anything changed.

`generateReport()` folds amounts without blending currencies. Single-currency sets pass raw sums through; mixed sets convert to `affiliates.currency.default` with current rates for live periods or dated rates for historical periods, and legs without an exchange rate null the whole total — read `by_currency` for the exact per-currency amounts:

```php
$report = $service->generateReport('2026-01-01', '2026-03-31');

$report['summary']['total_amount_minor']; // int|null, converted when mixed
$report['summary']['currency'];           // denomination of the totals
$report['summary']['converted'];          // true when FX math was applied
$report['summary']['conversion'];         // ['currency', 'as_of', 'source', 'rate_dates'] provenance, or null
$report['period']['observed_until'];      // Actual cutoff, separate from rate valuation date
$report['by_currency']['USD']['total_minor'];
```

Explicit selections via `summarizePayoutIds()` must be visible in the requested owner scope and fall within the requested window and observation cutoff; out-of-window selections are rejected rather than silently omitted. Date-only end dates include the full day, capped at the actual observation time.

Provider reconciliation requires a nonblank provider reference for completed, failed and cancelled outcomes. An existing recorded reference must match exactly; both payout and reservation retain the same reference. An unresolved submission or reversal cannot be manually marked terminal. If lookup cannot find a known provider reference, retain the reservation for investigation rather than resubmitting. Provider confirmation and routing remain the responsibility of the configured authorized provider integration; a reference alone does not prove a real payment.

Use `summarizePayoutIds($payoutIds, $start, $end)` for the same settlement summary over an explicit payout set (for example an owner-scoped batch). Conversions linked to a payout must share one legal payer, one currency and one affiliate: mismatched conversions are rejected, and provider submission rechecks the linked conversion set before sending. `PayoutReconciliation::reconcile()` also refuses to complete a mixed-currency payout — `currency_mismatches` in the report points at corrupt rows.

## Artisan Commands

### Process Scheduled Payouts

```bash
php artisan affiliates:process-payouts
```

Without `--min-amount` every balance is judged against its own `minimum_payout_minor` (which inherits the per-currency floor from `payouts.minimum_amounts_by_currency`, falling back to `payouts.minimum_amount`). Pass `--min-amount=N` to impose an additional floor of N minor units in each balance's own currency.

### Process Commission Maturity

```bash
php artisan affiliates:process-maturity
```

### Export Payout Data

```bash
php artisan affiliates:payout:export PAY-REF-1234
php artisan affiliates:payout:export 2d8ce0f4-... --path=/path/to/payout.csv
```

Exports a single payout (reference or UUID) with its linked conversions. The local CSV writer publishes atomically and fails on ambiguous references or filesystem errors. There is
no `affiliates:export-payouts` command and no `--from`/`--to` date range.

## Multi-Level Payouts

For MLM/upline structures, distribute commissions to uplines:

```php
// Configure in config/affiliates.php
'payouts' => [
    'multi_level' => [
        'enabled' => true,
        'levels' => [0.10, 0.05, 0.02], // 10%, 5%, 2% of commission
    ],
],
```

When a conversion is recorded, the upline API exposes the upline chain so multi-level commissions credit upline affiliates:

```php
use AIArmada\Affiliates\Features\Upline\Api\UplineApi;

$uplineService = app(UplineApi::class);

// Upline chain for a conversion's affiliate
$uplines = $uplineService->ancestors((string) $conversion->affiliate_id);
```


## Atomic scheduled claims

`affiliates:process-payouts` scans active affiliates in chunks. Both the Filament and console sweeps invoke the Payouts feature. For each eligible affiliate, `ClaimScheduledPayout` locks the affiliate and balance, rechecks active holds and active payouts, locks approved unlinked conversions, creates one unique operation, reserves the balance, and links the conversions through the Conversions reservation API in a single transaction, checking the linked count and amount before committing. Repeated or concurrent workers therefore observe the existing pending payout and cannot reserve the same funds twice. External Stripe, PayPal, or manual processing occurs after the claim transaction.

A bound payout cannot change its reservation identity, payee, amount, currency, owner or conversion count. Its reservation cannot be detached or reassigned, and claimed reservation terms are immutable. Terminal status updates, reconciliation and provider reversal refuse broken forward or reverse bindings rather than releasing funds or marking conversions paid.

## Independent settlement evidence

Bind `AIArmada\\Affiliates\\Contracts\\PayoutSettlementVerifier` in the host to an independent authoritative payment source. A verifier receives the immutable payout and operation snapshot, requested terminal outcome and optional reference. It must verify the actual transaction, legal payer, recipient, amount, currency and outcome before returning `VerifiedPayoutSettlement`. The package never supplies a production default or treats an operator assertion as confirmation. Direct completion and externally reported terminal reconciliation require this proof. The snapshot is rechecked under lock; evidence is stored on the payout with a globally unique provider transaction confirmation key. Its verified reference must match any already recorded provider reference and is persisted on both the payout and its reservation operation. The trusted leased processor path remains separate. A manual handoff reference is not a cash receipt; the host must independently correlate it with the payment transaction. No provider I/O occurs inside the action's settlement transaction.

## Provider idempotency and reconciliation

Every provider submission is tied to the durable `AffiliatePayoutOperation`. Stripe receives the operation UUID as its `Idempotency-Key`; PayPal receives a stable 30-character identity derived from that UUID as both `sender_batch_id` and `sender_item_id`. Provider calls use bounded connect/read timeouts and retries. Retryable HTTP failures, transport exceptions, and ambiguous duplicate responses are recorded as `unknown`, while the payout remains processing for reconciliation. Provider references are persisted on both the payout and its operation, including completion-blocked and status-lookup outcomes. Once recorded on the reservation operation, the reference cannot be discarded or reassigned. Raw provider or exception messages are never persisted or shown to operators.

Stripe reversals reuse a deterministic reversal idempotency key and are recorded locally as `reversed`. The reversal claims a short operation lease before calling Stripe outside the database transaction, then finalizes only if the lease is still current. A successful reversal releases the payout reservation through the canonical failed-payout path; an ambiguous provider outcome clears the lease and leaves the payout processing with `REVERSAL_OUTCOME_UNKNOWN`. Retry the reversal using the same operation so the original idempotency key is reused.

`PayoutReconciliationQueries::auditAffiliateBalance()` compares available
balance with approved commissions, open payout reservations, completed payout
debits, and paid conversions attached to completed payouts. Reservation and
debit amounts come from unreleased operations with a balance sequence, using
the operation's affiliate, legal payer and currency. Pass that payer reference to the audit; payout payee identity must match the affiliate.
Directly marked paid conversions are already removed from the approved total; a later direct
paid reversal remains a negative available-balance clawback. This audit does
not infer reservations for record-only payout rows.

### Verify or select an existing payout method

Call the owning feature API from authorized administrative code. Both operations require the affiliate ID and the payout method ID.

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutMethodAdministration;

$methods = app(PayoutMethodAdministration::class);
$methods->verify($affiliateId, $methodId);
$methods->selectDefault($affiliateId, $methodId);
```

## Legal payer isolation

Configure `AFFILIATES_SINGLE_PAYER_REFERENCE` only when one approved legal entity owns every commission obligation and provider account in the installation. Multi-payer hosts must bind `CommissionPayerResolver` and `PayerPayoutRouter` to explicitly approved payer identities and provider routes. No default payer is inferred from affiliate, merchant, owner or currency. The resolver must be local and deterministic; the router's `routeReference` must not perform external I/O. The router's `processor` must resolve the specific immutable provider route, not a current default account. Changing an already claimed method or route refuses retry. Balance reads and scheduled claims require a payer reference, and audits identify each payer/currency pair. The available sum across payers is reporting only, never a shared spendable balance. Actual payer approval and provider onboarding remain host responsibilities.

## Payout allocation evidence

`PayoutAllocationEvidence` is the canonical read-only seam for merchant-side ledger
reconciliation (for example the Network `AffiliateLedger`):

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutAllocationEvidence;
use Carbon\CarbonImmutable;

$evidence = app(PayoutAllocationEvidence::class);
$row = $evidence->forConversion($conversionId);                          // ?array
$rows = $evidence->forSourceReference($externalReference);               // list<array>, capped at 500 rows by default
$historical = $evidence->forSourceReference($externalReference, CarbonImmutable::parse('2026-06-30T23:59:59Z'), 200);
```

`forSourceReference()` accepts an optional `$limit` from 1 to 500 and returns at most that
many rows in `occurred_at` order.

Every row carries exact conversion/source identity: `conversion_id`, `conversion_type`,
`event_type`, `origin`, `source_reference`, `accepted_external_leg_id`, `source_ref`,
`source_scope`, `affiliate_id`, `program_id`, `payer_reference`, owner tuple and `currency`.
Reads are exact current-owner scoped (`forOwner()`); global or cross-owner rows are never
returned. Each row also reports `commission_minor`, signed `adjustment_minor` and
`reversal_minor` from direct children matching the same owner, payer, currency and active
adjustment statuses (rejected or other-currency children are ignored), `reversed_minor`,
`net_minor`, `allocated_minor`, `verified_paid_minor`, `allocation_valid`, payout identity
fields, `occurred_at`, and the read's `as_of`.

`verified_paid_minor` is nonzero only for a completed payout carrying a non-empty
settlement confirmation key, non-empty settlement evidence and `paid_at`, where the
conversion itself is settled (`Paid` or later `Reversed` with `paid_at`), and the payout's
payee, owner, affiliate, payer, currency, conversion count and total all match the full
linked conversion allocation. Owner and payer comparisons use PostgreSQL null-safe tuple
comparison, so global rows or partial owner tuples can never be mixed into a tenant payout
even when the aggregate count and total happen to match. Completed status alone, missing
settlement proof, an out-of-band attached conversion, or an Approved conversion is never
reported as paid. `forConversion($id, $asOf)` and `forSourceReference($reference, $asOf)`
both enforce the event occurrence cutoff; a conversion or linked allocation conversion that
occurred after `asOf` is excluded, and allocation validation requires the payout to have
existed by `asOf`. Historical `as_of` before `paid_at` returns `allocated` with zero
verified payment; cancellation, failure, and rejection timestamps after `asOf` do not
retroactively change the historical state, and `payout_status` is reported only once the
terminal timestamp is proven by `as_of`. `state` is one of `unallocated`, `allocated`,
`verified_paid`, `partially_reversed`, `reversed`, `rejected`, or `verified_adjustment`;
negative linked adjustments are reported as verified adjustments rather than positive
payments. Reads are owner-scoped; there is no second ledger and no cross-owner payout
linkage is ever reported.

Provider polling must independently match the operation and payout identity, destination, net amount, currency and provider reference. Stripe polling rejects reversed or partially reversed transfers and ambiguous transfer-group results. PayPal polling requires the matching single payout item and its transaction status, not merely a successful batch. Missing or conflicting proof leaves settlement unresolved. Stripe transfer confirmation establishes delivery to the connected account, not a separate bank deposit. Manual and externally reported settlement still require a distinct independent verification contract.
