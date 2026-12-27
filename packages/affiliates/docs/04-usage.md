---
title: Basic Usage
---

# Basic Usage

This guide covers common workflows for tracking affiliates, recording conversions, and managing commissions.

## Attaching Affiliates to Carts

### Using the Current Cart (with aiarmada/cart)

```php
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;
use AIArmada\Cart\Runtime\CartManagerInterface;

$cart = app(CartManagerInterface::class)->getCurrentCart();
$affiliate = app(AffiliateDirectory::class)->findByCode('PARTNER42');

if ($affiliate !== null) {
    app(CartAttribution::class)->attach($affiliate->id, $cart, [
    'utm_source' => 'newsletter',
    'landing_url' => url()->current(),
    'subject_type' => 'product',
    'subject_key' => 'SKU-1001',
    'subject_instance' => 'web',
    'subject_title_snapshot' => 'Pro Plan',
    ]);
}
```

### Using Actions Directly

```php
use AIArmada\Affiliates\Features\Attribution\Api\CartAttribution;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory;

$affiliateLookup = app(AffiliateDirectory::class);

// Find affiliate by code
$affiliate = $affiliateLookup->findByCode('PARTNER42');

// Attach to cart with context
$attribution = app(CartAttribution::class)->attach($affiliate->id, $cart, [
    'source' => 'instagram',
    'campaign' => 'summer-sale',
]);
```

## Cookie-Based Tracking

The `TrackAffiliateCookie` middleware automatically captures affiliate visits from URL parameters:

```
https://yoursite.com/products?aff=PARTNER42&utm_source=instagram
```

Recognized parameters (configurable):
- `aff`
- `affiliate`
- `ref`
- `referral`

The middleware:
1. Captures the affiliate code from the URL
2. Creates an `AffiliateAttribution` record with UTM data
3. Sets a tracking cookie (default: 30 days)
4. Links the attribution to the cart when shopping begins

The service provider automatically excludes the tracking cookie from
Laravel's cookie encryption, so `CartBridge::hydrateAffiliateFromCookie()`
sees the same value in controllers that the middleware wrote. No app
configuration is needed for this.

### Consent Management

For GDPR compliance, enable consent requirement:

```php
// config/affiliates.php
'cookies' => [
    'require_consent' => true,
    'consent_cookie' => 'affiliate_consent',
],
```

Set the consent cookie when user accepts:

```php
Cookie::queue('affiliate_consent', '1', 60 * 24 * 365);
```

## Public Referral Entry Capture

When `affiliates.public_pages.enabled` and `affiliates.public_pages.auto_register_middleware` are both `true`, the package appends the `CaptureAffiliateReferralFromPath` middleware (alias `affiliates.referral_path`) to the global middleware stack. It runs after the framework's global prerequisites but before routing, so no entry route is registered; instead, any URL ending in `/r/{affiliateCode}` is captured. The global `TrackAffiliateCookie` tracker is appended after it, so a successful path capture short-circuits the tracker and its issued cookie is not overwritten by the request's prior cookie:

Examples:

```text
https://shop.test/r/PARTNER42
https://shop.test/offers/spring/r/PARTNER42?sort=new
```

The middleware resolves an eligible affiliate and redirects back to the prefix path with the incoming query string preserved. It records the visit and sets the affiliate cookie only when cookie tracking is enabled, configured Do Not Track restrictions permit it, and any required consent has been granted. The `home` and `checkout` destinations under `affiliates.public_pages.route.destinations` feed the `entry_url`/`checkout_url` links in the public-page referral payload below.

## Public Page Referral Context

`HydratePublicAffiliateReferralContext` is the request middleware that turns the stored referral into a small public-page payload for banners, hero copy, and checkout entry points.

When `affiliates.public_pages.auto_register_middleware` is enabled, the middleware is pushed into the `web` group automatically. You can also attach it manually with the alias:

```php
Route::middleware('affiliates.public_context')->group(function (): void {
    Route::view('/landing', 'landing.show');
});
```

The package also shares the resolved context with all views using the configured `affiliates.public_pages.view_data_key` (default: `affiliateReferral`).

Typical payload fields include:

- `code`
- `name`
- `default_voucher_code`
- `entry_url`
- `checkout_url`

The package ships a ready-made banner view at `affiliates::components.public-referral-banner` that expects this payload shape, so applications can reuse or adapt it for public landing pages and checkout surfaces.

## Recording Conversions

### From Cart

```php
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;

// Record conversion when order is placed
app(CartConversionRecording::class)->record($cart, [
    'external_reference' => $order->reference,
    'subtotal' => $order->subtotal_minor,
    'total' => $order->total_minor,
    'conversion_type' => 'purchase',
]);
```

### Orders Integration (Auto Attribution)

When the Orders package is installed, it can emit a commission attribution event on payment.
The Affiliates package resolves the normalized attribution for the original cart and records
conversions automatically.

Each accepted referral visit updates `last_referred_at`; the first visit keeps
its `first_seen_at`. The shared checkout winner protocol uses only
`last_referred_at` as the engine touch; a null value means the engine has no
touch. A repeat click refreshes that touch without using cookie-maintenance
timestamps as the business touch time.

```php
use AIArmada\Orders\Models\Order;

$order = Order::create([
    // ...
    'metadata' => [
        'cart_id' => $cart->getId(),
    ],
]);
```

Checkout integrations that record commissions from child line items (for
example, one event registration per paid ticket line) should mark the frozen
order `payment_data.affiliate_commission.strategy` as `registration_lines`.
The generic order listener skips that marked order so it cannot create a
second order-level commission. After payment, the integration can call
`app(CartConversionRecording::class)->recordFrozen($cart, $attributionId, $payload)` for each eligible child record. This method requires
a commercial-purpose affiliate and preserves the frozen attribution as the
sole commission source. Use a stable per-child `idempotency_key` and
`external_reference`; the normal conversion status and maturity rules still
apply. Dawah/share-purpose affiliates are impact-only and must never be used
for paid commissions.

### Order-Line Commissions

When `commissions.line_pricing.enabled` is on (the default) and the order has item rows, the
orders listener prices commission from eligible order lines instead of the whole-order total.
Each line is persisted on the conversion (`affiliate_conversion_lines`) with its basis,
apportioned discounts/shipping, and commission share, so partial refunds can reverse exactly
the refunded lines against the original basis.

Basis components are configurable per program policy version (falling back to
`commissions.line_pricing`): discounts are included by default, tax and shipping are excluded
by default. Order-level discount and shipping totals are apportioned across lines by gross
weight with deterministic integer remainders. Line eligibility rules (`eligible` /
`excluded` with `skus`, `purchasables` as `type:id`, and `categories` from item metadata)
decide which lines earn. Item metadata may carry authoritative `affiliate_net_revenue_minor`
and `affiliate_margin_minor` values; with `basis_source: net_revenue` the net revenue becomes
the line basis. Affiliates never computes costs itself.

Partial line refunds are posted with `OrderLineRefundReversal::reverseLines($conversionId, [['order_line_key' => ..., 'quantity' => ...]], $refundReference)`.
The reversal is cumulative-rounded against the original line basis and idempotent per refund
reference. Recording an `OrderRefundRecorded` event whose refund row metadata carries
`affiliate_lines` applies the same reversal automatically.

### Versioned Program Policies

Program terms can be versioned with `ProgramPolicyAdministration`:

```php
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;

$admin = app(ProgramPolicyAdministration::class);
$versionId = $admin->createDraft($programId, [
    'commission_type' => 'percentage',
    'commission_value' => 2500,
    'maturity_days' => 14,
    'qualification_event' => 'delivered',
    'require_acceptance' => true,
    'line_pricing' => ['include_tax' => true],
    'budgets' => ['currency' => 'MYR', 'period' => 'monthly', 'program_minor' => 500000],
]);
$admin->activate($versionId);
$admin->accept($programId, $versionId, $affiliateId, $affiliateId, 'portal');
```

Activating a version supersedes the previously open version from the effective date; earlier
conversions keep their historical terms. Conversions stamp `program_policy_version_id` and
`mature_at` from the version effective at `occurred_at`. When a version requires acceptance,
commission recording fails until the affiliate accepts that version. Published terms are
immutable — publish a new version instead of editing.

### Persistent Customer Attribution

`CustomerAssignmentAdministration` binds an authoritative customer identity
(`customer_type` + `customer_id`) to an affiliate for an owner/program scope, independent of
any live cart:

```php
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;

$admin = app(CustomerAssignmentAdministration::class);
$admin->assign($affiliateId, $programId, 'user', (string) $user->id, [
    'consent' => ['given_at' => now()->toIso8601String(), 'source' => 'checkout'],
    'expires_at' => now()->addDays(365), // omit for lifetime
    'conversion_limit' => 12,            // omit for unlimited
]);
```

Assignments expire by duration or conversion count, can be terminated or explicitly
reassigned, and conflict while one is active. An affiliate with a live customer
assignment cannot be deleted; terminate the assignment first. Terminated and expired
assignments remain as historical evidence after the affiliate is deleted and cannot be
renewed for a deleted affiliate. Assignment creation and renewal lock the affiliate row
in the same transaction used by affiliate deletion, so concurrent assign, reassign,
renew, and delete attempts serialize on that row instead of leaving a live assignment
behind for a deleted affiliate. The same live-assignment predicate is available to
callers inside a transaction through
`CustomerAssignmentRemovalGuard::hasLiveAssignments($affiliateId, $connectionIdentity)`:
it locks the affiliate row (harmlessly re-acquiring it when the caller already holds it
in the same transaction) before reading assignments, and affiliate deletion uses that
exact predicate. Bounded candidate selection should apply
`CustomerAssignmentRemovalGuard::excludeAffiliatesWithLiveAssignments($query, $connectionIdentity)`
to the affiliate query before `limit()`, so live-assignment affiliates never consume
selection slots; the locked predicate above remains the authoritative per-candidate
recheck. Assignment writes validate that the affiliate
and program exist in the assignment owner scope and that the affiliate holds an active
program membership when a program is set. When customer attribution consent is required,
consent evidence must include a non-empty source and a `given_at` timestamp at or before the
assignment or conversion event. Eligibility is evaluated at the event occurrence time:
`assigned_at` must not be after the event, termination or expiry must not have taken effect
by then, and count limits must remain. Deterministic conflict selection prefers the exact
requested program and owner-scoped assignment, then the latest `assigned_at` and lowest ID.
A delayed event can therefore use an assignment that has since been terminated, while an
exhausted or terminated-before-event assignment is never revived. Recording a conversion
with `customer_type`/`customer_id` in the payload resolves the assignment server-side
(explicit `affiliate_id` in the payload still wins), stores the customer identity on the
conversion, and consumes one use only when the conversion row is newly created. Affiliates
stores only the assignment reference — customer and billing records stay in their owning
packages. Native commission rules receive the authoritative event classification in their
pricing context (`conversion_type`, `event_type`, `is_first_purchase`, `is_repeat_purchase`,
`is_renewal`, `is_recurring`, `purchase_type`, `renewal_of`, classification source/evidence,
and explicitly named first/repeat *affiliate-conversion* fields). First, repeat, and renewal
pricing is resolved through the `ConversionClassificationReader` contract and authoritative
`ConversionClassificationEvidence`: the native Orders integration derives purchase history
from qualifying paid owner/customer orders before the event (excluding the same order,
deterministic paid_at/id ordering). Native Orders no longer treats the existence of an
earlier same-customer paid order as renewal proof: `renewal_of`/subscription claims require an
authoritative renewal relationship returned by the bound `ConversionClassificationReader`
(or a verified native relation) matching the claimed renewal evidence; an ordinary second
purchase whose metadata references an unrelated earlier purchase remains `unknown` and gets
no renewal reward. Generic events use the fail-closed null reader by default, leaving the
classification `unknown` and the first/repeat/renewal/recurring flags unset so first-purchase
and recurring rules do not match without authoritative evidence. Leads or other non-purchase
events, prior `AffiliateConversion` rows, unattributed orders, and unverified
subscription/renewal claims never establish a first merchant purchase or renewal; ordinary
repeat purchases still satisfy recurring pricing through `is_repeat_purchase`/`is_recurring`
(or their explicit `is_repeat_affiliate_conversion` fields where configured), and
`first_purchase`/`recurring` rule types only match their respective validated classification
while caller-supplied booleans do not override evidence. The same pricing context and
order-evidence derivation back managed Network local-order commissions
(`ConversionPricingContextReader`), so identical order facts price identically in
independent and integrated modes; `CalculateRuleCommission` additionally exposes
`calculateForOrderLines` for delegated per-line pricing from authoritative order lines.
Accepted per-line terms are the immutable `CommissionLineSchedule` in the Commissions Api:
one exact monetary evaluation (fixed-rate deduplication, volume bonuses, promotions and
bounds, all in arbitrary-precision integer math) prices initial lines and, via `reprice()`,
reprices corrected revenue proportionally with a conserved scaled basis total. The
aggregate `CommissionSchedule` delegates to the same evaluation as a single line and
records its original basis/revenue pair when repricing is basis-scaled. Stored terms are
strictly validated on reconstruction; missing or tampered terms are rejected. Corrections
to zero revenue reprice to zero; fixed and flat terms otherwise apply exactly as priced.
Per-line rule context exposes the line's own `sku`, `purchasable_type`/`purchasable_id`,
`product_id` (from the line purchasable), `category` and `category_id`; aggregate pricing
additionally carries the subject context. Aggregate-only corrections fail closed when the
surviving composition cannot be derived from a corrected total alone: mixed-rate line
terms, multiple fixed-rule dedup keys, a recorded line basis that differs from revenue
(excluded items, shipping, tax or discounts inside the corrected total), or an aggregate
basis that differs from revenue. Proportional repricing is accepted only when the
recorded basis equals revenue (and, for lines, rates are homogeneous); standalone
per-line quantity refunds remain the authoritative path when corrected line evidence
exists. Accepted schedules record policy provenance (`policy_version_id`,
`rate_policy_frozen`, `rate_policy_captured_at`) when a policy snapshot priced them.
Frozen rate policies price rules, volume tiers and promotions from the activation snapshot,
so later live rule, tier or promotion edits do not change frozen outcomes.
Repeat affiliate-conversion context also counts prior confirmed managed Network
conversions when the Network integration supplies that history evidence.

### Qualification, Maturity, and Budgets

`ConversionQualification::recordQualificationEvent($conversionId, 'delivered')` records the
authoritative event a policy version requires before maturity; `placeHold` / `releaseHold`
manage explicit unresolved holds. `ProcessConversionMaturity` honors the persisted
`mature_at` (policy `maturity_days`, falling back to `payouts.maturity_days`) and never
matures held or unqualified conversions.

Policy `budgets` terms commit liability transactionally per conversion after the conversion
is created: monetary ceilings (`program_minor`, `member_minor`, `campaigns`) and count
ceilings (`program_count`, `member_count`, `campaign_counts`) per `period` (`daily`,
`monthly`, `annual`, or `lifetime`), versioned with the accepted policy. The agreed budget
`currency` is authoritative: a conversion in another commission currency is converted at
`occurred_at` through the bound `FinancialRevenueRateProvider`, failing closed before
persisting the conversion when no approved rate exists. Count-only zero-commission events
still consume and exhaust count ceilings, and full release restores the consumed count.
Each budget row records the effective policy version and effective time; a newer version
updates monetary and count ceilings, including explicit `null` removal of a ceiling, while
a delayed event carrying an older version never overwrites a newer limit. When any binding
ceiling cannot cover the full request, nothing is partially committed: the conversion keeps
its full earned commission and records `budget_exhausted`, `budget_currency`,
`budget_requested_minor`, `budget_committed_minor`, and `budget_shortfall_minor` metadata
plus decision evidence. Each conversion with budget terms freezes its original requested
monetary and count obligation in `budget_requested_minor`/`budget_requested_count`, the
originally committed coverage in `budget_reserved_minor`/`budget_reserved_count`, the agreed
budget currency in `budget_currency`, and original conversion rate evidence in
`budget_rate`; `budget_committed_minor`/`budget_committed_count` track current coverage.
An initially exhausted event retains its requested obligation despite zero reserved and
committed coverage, and records the exhaustion/shortfall evidence above plus canonical
`budget_uncovered_currency`/`budget_uncovered_minor`/`budget_uncovered_count`. Line refunds,
reconciliation or ledger adjustments, void and reversal recompute net effective
commission/value from the original conversion plus effective adjustment children and convert
that net liability into the agreed budget currency using the frozen original rate — never a
live rate. Coverage and count are recalculated both down and up: releases reduce commitment
and release count on full reversal (including zero-commission count-only full refunds);
positive corrections restore released coverage or commit above the original reservation while
capacity remains. Re-commit/increase is all-or-nothing and bounded by every scope's locked
monetary ceiling and count ceiling. When capacity cannot cover the target, no partial commit
occurs, earned entitlement stays unchanged (no speculative obligation or phantom available
budget), and `budget_uncovered_currency`/`budget_uncovered_minor`/`budget_uncovered_count`
and the current shortfall/committed metadata record the difference. Uncovered/shortfall
evidence is refreshed on each recalculation and clears when the liability is refunded or
capacity is restored (including an initially exhausted event refunded to zero or later
committed once capacity exists). Zero-commission events retain frozen budget currency/rate
evidence so later corrections that make them payable are accounted at the original rate;
replays are idempotent and never double-commit.

### Decision Records and Reconciliation

Every recorded conversion writes an immutable decision record (attribution reason, accepted
policy, applied/excluded rules, basis, schedule or pricing inputs, FX evidence, maturity and
budget evidence). `ConversionDecisionReader::decisionFor($conversionId, $affiliateId)`
returns it only to the owning affiliate (or internal callers), and
`ConversionDecisionReader::replay($conversionId)` deterministically recomputes the
commission from the stored snapshot.

`ConversionReconciliation` compares recorded conversions against an
`AuthoritativeConversionSource` bound by the host merchant system and records durable
discrepancies (`missing_conversion`, `duplicate_conversion`, `incorrect_amount`,
`missing_refund_reversal`, `overdue_processing`). Run
`php artisan affiliates:reconcile-conversions` on a schedule; resolve discrepancies from the
admin UI or `ConversionReconciliation::resolve($discrepancyId, $evidenceClaimId)` — recovery
only posts canonical evidence-backed conversions/adjustments and never invents identities.

Authoritative rows may include `program_id`, `occurred_at`, `event_type`, `conversion_type`,
`channel`, `origin`, `source_scope`, `source_ref`, `accepted_external_leg_id`,
`scope_reference`, and `claimant_reference` in addition to the core sale and refund amounts.
Fresh evidence must match the stored owner tuple, affiliate, program, event and source
identity exactly; ambiguous or conflicting rows stay unresolved. Missing-conversion recovery
requires a program and occurrence time, records through the canonical recorder without an
explicit commission override, checks the resulting frozen-policy pricing and identity
against the authoritative terms before committing, and uses the same canonical event
idempotency key as native posting. Rejected or reversed existing events are never reopened
or duplicated. Incorrect amounts correct both commission and value deltas from the original
basis; refund recovery qualifies only exact-identity negative adjustments and ignores
positive corrections. Supplying `evidenceClaimId` requires the claim's latest accepted
evidence to be corroborated for the exact event, currency, verified amount, claimant and
merchant scope. Discrepancies hash their evidence and actual condition, so changed evidence
or a recurring mismatch after resolution creates a new open discrepancy record.

### Direct Recording

```php
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;

$conversion = app(CartConversionRecording::class)->record(
    cart: $cart,
    payload: [
        'external_reference' => 'ORD-12345',
        'total' => 15000,          // minor units
        'subtotal' => 14000,       // minor units
        'conversion_type' => 'purchase',
        'subject_type' => 'product',
        'subject_key' => 'SKU-1001',
        'subject_instance' => 'web',
        'subject_title_snapshot' => 'Pro Plan',
        'metadata' => [
            'customer_id' => $customer->id,
            'items' => $order->items->count(),
        ],
    ]
);
```

The payload keys are `total` and `subtotal` (minor units) — `value_minor` and `subtotal_minor`
are **not** read and would be silently ignored. The persisted row uses `value_minor`,
`subtotal_minor`, and `external_reference`.

## Conversion Rates and Reporting Currency

Conversions stamp the reporting exchange rate effective at `occurred_at` when it is available and representable in the stored eight-decimal scale (`commission_rate_to_base` + `commission_rate_base`). Stamped rates are read as exact decimals, never floats. Missing or unrepresentable rates are not fabricated; unstamped reports require dated historical evidence. Current-rate edits do not replace a stored rate. Read the stamped base-currency value from the `AffiliateConversion` **model** (not the returned `AffiliateConversionData` DTO) with `baseCommissionMinor()`, or convert explicitly with an as-of date:

```php
use AIArmada\CommerceSupport\Support\CurrencyConverter;

$converter = app(CurrencyConverter::class);
$converter->convertMinor(40000, 'MYR', 'USD', $periodEnd);
```

Mixed-currency summaries return per-currency legs plus one converted total carrying a `conversion` provenance block (`currency`, `as_of`, `source`). Payout batches stay single-payer and single-currency by construction: attaching a mismatched conversion throws, and reconciliation refuses to complete a mixed payout.

## Creating Subject-Aware Tracking Links

```php
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;

$link = app(TrackingLinkAdministration::class)->create((string) $affiliate->getKey(), 'https://example.com/products/sku-1001', [
    'params' => ['utm_source' => 'affiliate-campaign'],
    'link_style' => 'branded',
    'link_label' => 'summer',
    'subject_type' => 'product',
    'subject_key' => 'SKU-1001',
    'subject_instance' => 'web',
    'subject_title_snapshot' => 'Pro Plan',
    'subject_metadata' => [
        'category' => 'subscriptions',
    ],
]);
```

Callers may supply their own opaque public token atomically with `custom_slug`
(lowercase alphanumeric, 8–64 chars, globally unique). The token is stored on
the created link inside the same transaction that mints its managed short URL,
so callers never need a post-create update to attach a server-issued identity.
Omit it (or pass null) to leave the column empty; `tracking_url`, `short_url`
and `ttl_seconds` remain package-managed and prohibited inputs.

### Conversion Statuses

```php
use AIArmada\Affiliates\Enums\ConversionStatus;

ConversionStatus::Pending;    // Awaiting review
ConversionStatus::Qualified;  // Qualified and waiting for maturity processing
ConversionStatus::Approved;   // Approved and released toward payout eligibility
ConversionStatus::Rejected;   // Rejected (fraud, refund, etc.)
ConversionStatus::Reversed;   // Reversed after the fact (companion leg posted)
ConversionStatus::Paid;       // Commission paid out
```

Storage uses the matching Spatie states (`PendingConversion`, `QualifiedConversion`, `ApprovedConversion`, `RejectedConversion`, `ReversedConversion`, `PaidConversion`); assign state classes on write and use the enum for reads and interop.

Use `total` and `subtotal` as the conversion amount inputs. The persisted conversion uses
`value_minor` and `external_reference`; cart identity is resolved from the active attribution.

When the maturity workflow is enabled, conversions typically move from `Pending` into `Qualified`, remain in holding, and then become `Approved` when `affiliates:process-maturity` runs after the configured maturity window.

### Attributed Outcomes Without a Cart

Referral, signup, and engagement flows use `OutcomePosting::post()` with a
caller-owned namespaced business key. The key is hashed for the unique
`idempotency_key`, independent of affiliate/link, so one source transition
yields exactly one winner. Replays return the stored row untouched.

```php
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Data\AffiliateOutcomeDisposition;

$result = app(OutcomePosting::class)->post(
    $attributionId,
    'referral',
    'my-app:referral:'.$sourceTransitionId,
    ['dispatch_event' => false],
);

if ($result->disposition === AffiliateOutcomeDisposition::Created) {
    // Only creation mutates projections; Replayed/Rejected/NoAffiliate do not.
}
```

Insertion, persisted fraud-rule signals, rejection marking, and accounting run
in one same-connection transaction. `AffiliateConversionRecorded` dispatches
after commit only, gated by `dispatch_event`.

Direct attributed outcomes are evaluated at their own occurrence: an
occurrence at or after the attribution `expires_at` is rejected (#157). Use
`postInherited()` only when a child outcome derives from an already persisted
source outcome, such as a registration whose attendance check-in happens
after the landing window closed.

### Inherited Outcomes

`OutcomePosting::postInherited()` takes the source outcome's original
business key — the same caller-owned key passed to `post()` for the source —
plus the child's own conversion type, business key, payload and provenance.
There is no attribution id, affiliate id, link id, program id or owner
argument to supply: those identities are derived from the locked source
conversion and its locked attribution inside the posting transaction.
Caller-supplied `affiliate_id`, `affiliate_attribution_id`,
`affiliate_link_id` or `affiliate_program_id` values in payload/provenance
must match the derived identities or the call is rejected.

```php
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Data\AffiliateOutcomeDisposition;

$result = app(OutcomePosting::class)->postInherited(
    sourceBusinessKey: 'my-app:registration:'.$registrationId,
    conversionType: 'event_checkin',
    businessKey: 'my-app:checkin:'.$checkinId,
    payload: [
        'dispatch_event' => false,
        'occurred_at' => $checkinOccurredAt,
        'approved_at' => $checkinOccurredAt,
        'status' => ApprovedConversion::class,
        'subject_key' => 'registration:'.$registrationId,
    ],
);

if ($result->disposition === AffiliateOutcomeDisposition::Created) {
    // Only creation mutates projections; Replayed returns the stored child untouched.
}
```

Locked source semantics:

- The source conversion (found by `sha256(sourceBusinessKey)`) and its
  attribution are locked in the same transaction as the child insertion,
  fraud analysis and accounting. Lock order matches the existing native
  reversal/void and host source-first paths: locked source conversion,
  locked affiliate, locked attribution, then locked correction legs and
  locked fraud signals (fraud review previews the signal linkage — which
  is not immutable — then locks source, affiliate, and signal in the same
  order and revalidates the exact linkage under lock, failing closed if it
  changed), so a host that already locked the source (and its
  receipt/correction/fraud rows) in the same transaction simply re-locks
  rows it already holds; hosts should converge on this source-first order
  in their own transactions. Replay of an already-committed child is
  validated from its immutable persisted identity without taking locks.
  The source must be a root, attributed direct `OutcomePosting` outcome
  (cart/commercial allocations, external/verified-service legs, upline,
  policy-versioned, customer-assignment, corrected, awarded and
  performance-bonus rows are not direct outcomes) whose affiliate,
  attribution, link, program and owner still match the current locked
  attribution canonically; attribution identity drift after the source
  (link/program/affiliate replaced or cleared) fails closed. Inheritance
  is one hop: call again with the original direct source key for a later
  child instead of chaining from an inherited child.
- Attribution expiry is evaluated at the **source** occurrence, not the
  child occurrence: a source recorded inside the window keeps its accrued
  provenance for a later child, and the attribution is never extended or
  nulled. A source that occurred at or after `expires_at` is rejected.
- Ordinary program eligibility is likewise locked at the source occurrence
  against the canonical program from the source/attribution. The accrued
  link's identity is verified, but its later deactivation does not
  disqualify an ordinary inheritance and it is not supplied to the
  eligibility guard as an active link. Delegated sources are out of scope
  for inherited posting and fail closed: a canonical link carrying a
  participation grant (active or deactivated) is rejected with no
  eligibility fallback. This does not expand cross-owner delegated
  authority — direct outcome posting already rejects a cross-owner
  delegated program at the pre-existing owner reference gate (#157
  unchanged), so no supported direct delegated source exists to inherit
  from; hosts must not treat the inherited API as a delegated-program
  bypass.
- Sources that are rejected, reversed, verified-corrected (a
  `verified_correction_key` or reversal child leg exists), or carrying a
  confirmed fraud signal are rejected without writing a child. Host-side
  correction evidence that is not a Commerce conversion must be locked and
  checked by the host in its own transaction before calling, exactly as
  before; Commerce revalidates its own conversion, attribution, link,
  program, owner and fraud records under lock.
- The child keeps its true `occurred_at`/`approved_at` from the payload;
  there is no backdating and no expiry bypass flag. A child occurrence
  before the source occurrence is rejected.
- The persisted child records `inherited_source_business_key` and
  `inherited_source_conversion_id` in its metadata (caller-supplied copies
  are stripped and overwritten from the locked source). Both keys are
  immutable on the conversion model — adding, removing, or replacing them
  after insertion is rejected, as are changes to the inherited child's
  affiliate/attribution/link/program/owner/idempotency/occurrence identity;
  unrelated metadata edits and status transitions remain allowed.
  Idempotent replay
  by child business key — including the unique-violation race recovery —
  returns the stored child untouched only when it names the exact source
  conversion and business key with matching canonical
  affiliate/attribution/link/program/owner; a different source on the same
  attribution, or a direct child under the same key, is rejected instead of
  replayed. Symmetrically, an inherited child cannot be replayed through
  direct `post()`; replay it with `postInherited()` and the original source
  key. Valid replay still succeeds even if the source was later reversed.
  Rejected sources throw `InvalidArgumentException`; missing or
  unattributed sources throw `InvalidArgumentException` as well, so hosts
  should validate their frozen receipt first and only call when the source
  is expected to qualify.

Downstream hosts that freeze a source receipt (for example a registration
receipt keyed by the source business key) keep that freeze and their
source-validity checks inside their own transaction, then replace a direct
`post()` call for the child with `postInherited()` using the frozen source
business key and the child's true occurrence payload. Do not fake the child
occurrence to fit the attribution window, extend the TTL, or post the child
as attribution-free to work around expiry.

### Attribution-Free Outcomes

Outcomes without a landing attribution pass `null` as the first argument and
an explicit affiliate plus provenance instead. `subject_key` and `origin`
are required; `sharer_user_id`, `actor_user_id`, `affiliate_link_id`, and
`affiliate_program_id` are optional. Precedence is explicit `$provenance` >
`$payload` > attribution-derived defaults, and link/program integrity checks
validate the merged values. A link must belong to the affiliate; a program
must exist within its allowed owner scope. The affiliate is reloaded before
recording, so its persisted purpose determines commission eligibility even
when the caller holds a stale instance. Attributed outcomes apply the same
provenance precedence before validating link and program references.

```php
$result = app(OutcomePosting::class)->post(
    null,
    'host_signal',
    'my-app:signal:'.$sourceId,
    ['dispatch_event' => false],
    $affiliateId,
    ['subject_key' => 'subject:abc', 'origin' => 'host_signal'],
);
```

### Identity Credentials, Capabilities, and Claims

Reusable activity credentials and one-time ownership capabilities identify
affiliates that have no owner yet. The plaintext secret is returned once at
issuance; only its hash is stored.

```php
use AIArmada\Affiliates\Features\Identity\Api\IdentityProofApi;
use AIArmada\CommerceSupport\Data\RecordReference;

$proofs = app(IdentityProofApi::class);
$credential = $proofs->issueActivityCredential($affiliateId);
$capability = $proofs->issueOwnershipCapability($affiliateId);

$claim = $proofs->claim(
    $capability->plaintextSecret,
    new RecordReference($claimantType, $claimantId),
    true, // explicit caller authorization assertion
);

// Revocation preserves the permanent seal.
$proofs->revoke($claim->id);
```

Exactly one claim row ever exists per affiliate. Replaying a claim with the
same claimant returns the active claim; any other claimant — and any replay
after revocation — throws `SealedIdentityException`. Revocation preserves
the row as history. Mutating activity writers must use the same affiliate database transaction and call `IdentityProofApi::assertActivityWritable($affiliateId, $credentialId)` immediately before writing. The API acquires the affiliate lock before the credential lock and verifies the seal and credential, so in-flight activity racing a committing claim
is sealed instead of appending to sealed history. Claiming also permanently
sets `identity_sealed_at` on the locked affiliate row. Under PostgreSQL
`REPEATABLE READ`, an older activity transaction fails with SQLSTATE `40001`
when it tries to lock that changed row. Retry the entire activity transaction;
the fresh attempt observes the seal and throws `SealedIdentityException`.

## Commission Calculation

The `CommissionPricing` API calculates base commissions. It takes the subtotal in minor
units and returns the commission in minor units:

```php
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;

$calculator = app(CommissionPricing::class);

$affiliate->commission_type = CommissionType::Percentage;
$affiliate->commission_rate = 1000; // 10% (basis points)

$commission = $calculator->calculateBase($affiliate->commission_type, $affiliate->commission_rate, 14000); // 1400 = 14.00
```

Percentage math uses `affiliates.currency.percentage_scale` (default `100`, so 1000 basis points
= 10%) consistently across pricing, commission rules, schedules, promotions and volume tiers.
Fixed commissions ignore the amount entirely and return `commission_rate` as minor units.
Both paths run through `CommissionPricing::clamp()`.

### Commission Types

```php
use AIArmada\Affiliates\Enums\CommissionType;

// Percentage (in basis points: 1000 = 10%)
$affiliate->commission_type = CommissionType::Percentage;
$affiliate->commission_rate = 1000; // 10%

// Fixed amount (in minor units)
$affiliate->commission_type = CommissionType::Fixed;
$affiliate->commission_rate = 500;
```

## Working with Affiliates

### Commercial Participation

Affiliate profiles with no `purpose` value or the package's `general` purpose
participate in automatic rank upgrades, performance bonuses, upline/downline
metrics, conversion maturity, scheduled payout claims, and payout queues that
do not specify an affiliate. Hosts may store other opaque purpose values for
attribution-only or reward-recipient profiles; those values do not opt those
profiles into those automatic commercial workflows. Recording paths mint zero
commission for non-commercial purposes on every path (explicit amounts,
voucher overrides, program rules, weighted recipients, outcome payloads);
fixed `reward_award` settlement through the award policy is unaffected.
Attribution, recorded outcomes, and explicitly targeted awards or payouts
remain available. The package does not reinterpret host-specific purpose
values.

### Creating Affiliates

```php
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\States\Active;

$affiliate = Affiliate::create([
    'code' => 'PARTNER42',
    'name' => 'John Partner',
    'status' => Active::class,
    'commission_type' => CommissionType::Percentage,
    'commission_rate' => 1000, // 10%
    'currency' => 'MYR',
    'contact_email' => 'john@partner.com',
]);
```

### Affiliate Statuses

```php
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\States\AffiliateStatus;
use AIArmada\Affiliates\States\Disabled;
use AIArmada\Affiliates\States\Draft;
use AIArmada\Affiliates\States\Paused;
use AIArmada\Affiliates\States\Pending;

AffiliateStatus::normalize(Draft::class);    // Not yet active
AffiliateStatus::normalize(Pending::class);  // Awaiting approval
AffiliateStatus::normalize(Active::class);   // Active and earning
AffiliateStatus::normalize(Paused::class);   // Temporarily paused
AffiliateStatus::normalize(Disabled::class); // Disabled
```

Affiliate lifecycle is implemented with Spatie model states, not a backed enum. In write paths you can assign the state class directly, for example `Pending::class` or `Active::class`.

## Affiliate Upline / Downlines

### Viewing Downlines on the Dashboard

When an affiliate has downlines (affiliates they referred), the affiliate portal dashboard displays a **Your Network** section showing a table of direct downlines with their name, code, rank, conversion count, and status.

Downlines are loaded via the `children()` relationship on the `Affiliate` model (`parent_affiliate_id`).

Affiliate codes are globally unique, case-insensitive public identifiers. Use `AffiliateDirectory::codeAvailable($code)` to check availability without retrieving another owner's affiliate record. Registration accepts public profile and contact fields; commission type, rate and currency come from package configuration. Referral sponsorship is resolved and revalidated inside the registration transaction. PostgreSQL enforces code uniqueness at the database level through a functional `LOWER(code)` unique index.

### Registration with Referral Code

New affiliates can optionally enter a referral code during self-registration. If the code matches an existing affiliate:

- The new affiliate's `parent_affiliate_id` is set to the referrer
- The `UplineApi::add()` is called to build the closure table when upline features are enabled

```php
// The portal registration form includes a "Referral Code (optional)" field.
// When a valid code is submitted, the new affiliate is automatically linked
// as a downline of the referring affiliate.
```

### Working with the Upline Programmatically

```php
use AIArmada\Affiliates\Features\Upline\Api\UplineApi;

$upline = app(UplineApi::class);

// Get direct downlines
$downlines = $upline->descendants((string) $affiliate->getKey(), 1);

// Get entire downline tree
$allDownlines = $upline->descendants((string) $affiliate->getKey());

// Get upline
$ancestors = $upline->ancestors((string) $affiliate->getKey());

// Build a tree structure for visualization
$tree = $upline->tree((string) $affiliate->getKey(), $maxDepth = 3);
```

### Querying Affiliates

```php
use AIArmada\Affiliates\States\Active;
use AIArmada\Affiliates\States\AffiliateStatus;

// Get active affiliates
$active = Affiliate::query()
    ->where('status', AffiliateStatus::normalize(Active::class))
    ->get();

// Find by default voucher code
$affiliate = $service->findByDefaultVoucherCode('SUMMER20');

// Read the affiliate and its separate payer-and-currency balances.
$affiliate = Affiliate::query()->findOrFail($id);
$balances = app(\AIArmada\Affiliates\Features\Conversions\Api\BalanceReader::class)
    ->forAffiliate((string) $affiliate->getKey());
```

## Events

Listen to affiliate events for automation:

```php
use AIArmada\Affiliates\Events\AffiliateAttributed;
use AIArmada\Affiliates\Events\AffiliateConversionRecorded;

// In EventServiceProvider
protected $listen = [
    AffiliateAttributed::class => [
        SendWelcomeEmail::class,
        NotifySlack::class,
    ],
    AffiliateConversionRecorded::class => [
        UpdateAffiliateStats::class,
        SendConversionNotification::class,
    ],
];
```

## Facades

Use the `Affiliate` facade for lookup access:

```php
use AIArmada\Affiliates\Facades\Affiliate;

$affiliate = Affiliate::findByCode('PARTNER42');
```

## Artisan Commands

Scheduled work (daily stat aggregation, commission maturity, rank upgrades, performance bonuses,
scheduled payouts, payout CSV export) is covered in [Artisan Commands](11-commands.md). The six
commands are `affiliates:aggregate-daily`, `affiliates:process-maturity`,
`affiliates:process-ranks`, `affiliates:award-bonuses`, `affiliates:process-payouts`, and
`affiliates:payout:export`. With `affiliates.owner.enabled` on, each command iterates owner
contexts automatically.


## Public handles and permanent campaign URLs

Affiliates receive a generated public `handle` on creation. Pass `handle` to
`AffiliateAdministration::create()` to choose one, or update the owned affiliate's `handle`
when `affiliates.handles.allow_custom` is enabled. Values are normalized to
lowercase and globally unique across affiliate owners in this installation.
Handles are public branding; attribution continues to use the affiliate ID.

Install `aiarmada/links` to create saved tracking links. `CreateTrackingLink`
defaults to a permanent `/go/{token}` URL; `link_style => branded` creates
`/go/{handle}/{label}-{token}`. The handle is saved on the tracked link at issuance.
Changing the affiliate's handle only affects new links. Arbitrary URL overrides
and the old signed-link generator are removed; use `expires_at` for deliberate
row-level expiry. No aliases or historical backfills are supplied.

The redirect forwards the baked `aff_link` row ID to the destination. Cookie
tracking resolves the affiliate through that saved link, so changing a handle or
tracking code cannot move attribution. Configure allowed destinations and install
the affiliate cookie middleware on the destination application. Deactivation,
inactive affiliates, explicit expiry, and click limits stop redirects.

## Metadata-selected identity reads

`ReadAffiliateIdentitiesByMetadata` resolves the first exactly owned affiliate or the active global affiliates claimed by a persisted owner/claimant. Supply an explicit nonempty metadata selection and an already authorized identity model on the same connection. The query returns IDs only, excludes revoked claims and foreign-owned profiles, and applies exact owner restrictions even when automatic owner scoping is disabled. Host-specific marker definitions and actor authorization remain the caller's responsibility.

Cross-owner reporting may use `activeGlobalClaimIdsForType()` as an ID-only subquery inside explicit global context after host authorization. It shares the active, global, metadata-selected claim predicate with individual claimant reads and does not return verifier hashes or claimant records.

## Independently verified merchant event identity

The host implements `Features/Attribution/Api/MerchantEventEvidenceVerifier` using independently authenticated transaction evidence. The returned `VerifiedMerchantEvent` identifies the provider namespace and its stable economic-event ID, merchant scope, amount, currency, occurrence and verified attribution evidence. When the same event belongs to a native Commerce order, the verifier supplies its persisted order UUID as `localOrderId`. A null value is an affirmative remote-only classification, not a fallback for unknown correlation. If the verifier cannot establish the source or its classification, it must return null instead of constructing evidence.

The Attribution feature claims a global, immutable hash of the provider identity and verified terms. Replays with identical terms are accepted; changes to merchant scope, amount, currency, occurrence, attribution evidence or native/remote classification are rejected. Independently verified aliases of a native order may use different external references without creating another obligation. Remote-only events remain bound to their original reference. Claims contain only hashes and are not commission postings, settlement records or evidence of cash payment. A provider integration and actual legal authorization must be supplied by the host.

## Referral evidence

Each accepted referral records a visit touchpoint in the attribution transaction. Cart attachment records a separate cart touchpoint. Both store the supplied user agent and a pseudonymized IP address. Fingerprint evidence is recorded only when fingerprint tracking is enabled. When consent is required, only the configured consent cookie authorizes referral tracking.
