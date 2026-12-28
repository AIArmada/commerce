---
title: Services Reference
---

# Services Reference

## Canonical API: Actions

The canonical orchestration surface for affiliates is the `Actions` tree. Prefer these over direct service calls:

### Affiliates Actions (`Actions/Affiliates/`)

| Action | Purpose |
|--------|---------|
| `app(AffiliateLifecycle::class)->approve($affiliateId)` | Approve a pending affiliate |
| `app(CartAttribution::class)->attach((string) $affiliate->getKey(), $cart, $context)` | Attach an affiliate to a cart |
| `app(CartAttribution::class)->attachFromCookie($cart, $cookieValue, $context)` | Attach from cookie tracking |
| `app(AffiliateAdministration::class)->create($data)` | Create a new affiliate |
| `app(TrackingLinkAdministration::class)->create((string) $affiliate->getKey(), $destinationUrl, $attributes)` | Create a tracking link |
| `app(AffiliateLifecycle::class)->reject($affiliateId)` | Reject an affiliate |
| `app(AffiliateLifecycle::class)->disable($affiliateId)` | Disable an affiliate |
| `app(AffiliateLifecycle::class)->pause($affiliateId)` | Pause an affiliate |
| `app(CartAttribution::class)->detach($cart)` | Detach the affiliate from a cart |
| `app(AttributionActivity::class)->touch($cookieValue, $context)` | Touch cookie attribution |
| `app(AttributionTracking::class)->track($code, $context, $cookieValue)` | Track a visit by code |

Public referral path capture and view context are handled by the Attribution feature's middleware. Use the `affiliates.referral_path` and `affiliates.public_context` aliases.

### Conversions Actions (`Actions/Conversions/`)

| Action | Purpose |
|--------|---------|
| `app(ConversionMaturity::class)->mature($conversionId)` | Mature a single conversion |
| `app(ConversionMaturity::class)->process()` | Process batch maturity |
| `app(CartConversionRecording::class)->record($cart, $payload)` | Record a conversion |
| `app(ConversionAdministration::class)->reverse($conversionId, $reason)` | Reverse a conversion (negated companion) |
| `app(ConversionAdministration::class)->voidConversion($conversionId, $reason)` | Settle a conversion as not payable |

`RecordAffiliateConversion` accepts `origin` and `source_ref` in the
payload to stamp provenance (e.g. `origin: network` with the network
link code in `source_ref`). External ledger identity includes `event_type`; external commission is persisted exactly as resolved by its source, not clamped by merchant commission settings. `ReverseAffiliateConversion` is idempotent
on (conversion, reason): the original is marked reversed and a negated
companion conversion posts, so sum-based readers stay correct.
`VoidAffiliateConversion` rejects holding/approved conversions
(holding/available voided) and routes paid conversions through
reversal (clawback leg); terminal states are idempotent no-ops. Both
refuse conversions reserved by an open payout — see
`AffiliateConversion::assertNotReservedByOpenPayout()` in
[Models](05-models.md).

### Payouts Actions (`Actions/Payouts/`)

| Action | Purpose |
|--------|---------|
| `app(PayoutAdministration::class)->create($affiliateId, $conversionIds, $attributes)` | Create a payout batch |
| `app(PayoutAdministration::class)->updateStatus($payoutId, $status, $notes)` | Update payout status |

Manual commission payout creation rejects purpose-tagged affiliates. A payout
containing only the fixed `reward_award` backing conversion can use the rewards
award-settlement seam only when
`affiliates.payouts.reward_award_settlement.enabled` is true. The switch
defaults to true for package consumers; host applications may pin it off. When
disabled, the completion gate rejects that payout as well. A mixed payout with
any commercial conversion does not qualify for the carve-out. Other
conversions from purpose-tagged affiliates cannot be added to a payout.

Completion runs through a single eligibility gate.
`AssertPayoutCompletable` resolves the affiliate from the linked
conversions, or from the payout payee for manual-record payouts that
link none; payouts whose conversions span more than one affiliate are
refused outright, since a payout must belong to one affiliate. The gate
then refuses affiliates that can no longer receive payouts
(throwing `PayoutCompletionBlockedException`, an
`InvalidArgumentException`) — unless the payout was created with a
`payout_override_reason` for a disabled affiliate. The validated reason
is stamped onto `metadata.payout_override` at creation, either via
`app(PayoutAdministration::class)->create($affiliateId, $ids, ['payout_override_reason' => ...])` or via the
payout create form's override field (caller-supplied metadata can never
forge it), and the completion time is recorded as
`override_completed_at`. Completing a reserved payout also asserts
every linked conversion left `Approved` in the same write; a drifted
conversion aborts the whole completion instead of paying a partial
batch. Manual-record payouts complete as bookkeeping records: the
eligibility gate applies, but no balance is debited because no funds
were reserved — see the reconciliation caveat in
[Troubleshooting](99-troubleshooting.md).

## CommissionPricing

Calculates a commission from a single affiliate and a subtotal. It also exposes the shared commission clamp.

```php
use AIArmada\Affiliates\Features\Commissions\Api\CommissionPricing;

$calculator = app(CommissionPricing::class);

// calculateBase(CommissionType $type, int $rate, int $subtotalMinor): int
$commissionMinor = $calculator->calculateBase($affiliate->commission_type, $affiliate->commission_rate, 14000);
```

A fixed-rate affiliate returns `commission_rate` verbatim; a percentage
affiliate multiplies by `commission_rate / (affiliates.currency.percentage_scale * 100)`
(default `100`, so `1000` = 10%). Multi-level/upline allocation, volume tiers,
promotions, and rule context live in `Features\Commissions\Api\CommissionRuleCalculation`
and `AllocateUplineCommissions`, not here.

Per-program rules, volume tiers, and promotions are evaluated by
`CommissionRuleCalculation::calculate()` with the affiliate's program rules
using the same `affiliates.currency.percentage_scale` denominator; volume tiers
evaluate attainment over each tier's own `period` window; see [Programs](07-programs.md).

## PayoutReconciliationQueries

Reconciles payouts with external payment providers.

```php
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliationQueries;

$service = app(PayoutReconciliationQueries::class);

// Reconcile with provider — true when the payout actually changed
$changed = app(\AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliation::class)->reconcile($payoutId, 'paid', ['reference' => 'TXN-456']);

// Failed or cancelled outcomes release reserved funds atomically.

// Get payouts still needing reconciliation
$pending = $service->payoutIdsNeedingReconciliation();
```

## FraudApi

Real-time fraud detection. Rules are tagged `affiliates.fraud_rule`; both
entrypoints return an immutable `FraudAssessment` containing `allowed`, `score`, and `signals` (a list of immutable `FraudSignalRecord` DTOs).

```php
use AIArmada\Affiliates\Features\Fraud\Api\FraudApi;

$service = app(FraudApi::class);

// Analyze an inbound click
$result = $service->analyzeClick((string) $affiliate->getKey(), request()->ip(), request()->userAgent());
$result->allowed;  // false once score >= affiliates.fraud.blocking_threshold
$result->score;
$result->signals;   // FraudSignalRecord[]

// Analyze a recorded conversion
$result = $service->analyzeConversion((string) $conversion->getKey());

// 30-day rolling risk profile for an affiliate
$profile = $service->getRiskProfile((string) $affiliate->getKey());
// ['total_score', 'severity', 'signal_count', 'by_rule', 'pending_review', 'confirmed']
```

Individual checks live in `Features/Fraud/Extensions/` (velocity, self-referral, device
fingerprint, geo anomaly, unusual amount, rapid conversion). See
[Fraud Detection](09-fraud-detection.md).

## UplineApi

Manages affiliate upline hierarchies (MLM).

```php
use AIArmada\Affiliates\Features\Upline\Api\UplineApi;

$service = app(UplineApi::class);
```

### Methods

```php
// Add an affiliate under a sponsor
$service->add((string) $affiliate->getKey(), (string) $sponsor->getKey());

// Get upline affiliates
$uplines = $service->ancestors((string) $affiliate->getKey());

// Get downline affiliates
$downlines = $service->descendants((string) $affiliate->getKey());

// Team sales for a period, measured in the affiliate currency
$teamSales = $service->teamSales((string) $affiliate->getKey(), $from, $to);
```

Revenue thresholds (team sales, rank metrics, volume tiers, program eligibility) use `RevenueVolume` with complete approved financial valuation at the relevant occurrence or period-end date. The host must bind `FinancialRevenueRateProvider` for cross-currency decisions; reporting rates never authorize financial thresholds. Missing evidence defers the affected calculation or denies eligibility, rather than counting a partial total. The top-performer leaderboard requires a comparable complete valuation for mixed currencies; missing evidence defers the ranking and prevents an incorrect award. See [Configuration](03-configuration.md).

## RankQualificationApi

Manages affiliate rank progression.

```php
use AIArmada\Affiliates\Features\Upline\Api\RankQualificationApi;

$service = app(RankQualificationApi::class);
```

### Methods

```php
// Highest rank the affiliate currently qualifies for (or null)
$rank = $service->evaluate((string) $affiliate->getKey());

// Qualification metrics, measured in the affiliate currency
$metrics = $service->calculateMetrics((string) $affiliate->getKey());
// ['personal_sales', 'team_sales', 'active_downlines', 'lifetime_value']

// Re-evaluate every affiliate (returns upgrade count)
$upgraded = $service->processAllRankUpgrades();

// Manually pin or clear an affiliate's rank
$service->assignRank((string) $affiliate->getKey(), (string) $rank->getKey());
```

## Program feature APIs

Manages affiliate programs and memberships.

```php
use AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment;
use AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader;
use AIArmada\Affiliates\Features\Programs\Api\ProgramTierManagement;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;

// Join (enroll) an affiliate in a program
$membership = app(ProgramEnrollment::class)->join($affiliate->id, $program->id);

if ($membership !== null) {
    app(ProgramEnrollment::class)->leave($affiliate->id, $program->id);
}

// Approve a pending membership
app(\AIArmada\Affiliates\Features\Programs\Api\MembershipReviewApi::class)->approve($membership->id, approvedBy: 'admin-1');

// Upgrade tier — takes the affiliate + program, not the membership
app(ProgramTierManagement::class)->upgrade($affiliate->id, $program->id, $goldTier->id);

// Membership lookups
app(ProgramMembershipReader::class)->find($affiliate->id, $program->id)?->active ?? false;            // bool
app(ProgramMembershipReader::class)->find($affiliate->id, $program->id);       // ?MembershipRecord
app(ProgramMembershipReader::class)->programIds($affiliate->id);          // list of program IDs
app(MerchantCatalog::class)->availablePrograms();                    // list of program IDs — no affiliate argument
app(ProgramTierManagement::class)->processUpgrades($program->id);             // int
```

## DailyStatsWriter

Aggregates daily statistics for reporting. Stats are stored one row per affiliate, date, and currency; money never blends across currencies.

```php
use AIArmada\Affiliates\Features\Reporting\Api\DailyStatsWriter;
use Carbon\CarbonImmutable;

$service = app(DailyStatsWriter::class);

// Aggregate every affiliate for one date (returns affiliate count).
$service->aggregate(CarbonImmutable::today());

// Aggregate one affiliate for one date (returns one stat per currency).
$stats = $service->aggregateForAffiliate((string) $affiliate->getKey(), CarbonImmutable::today());

// Backfill a date range (returns total affiliate-days processed).
$service->aggregateRange($startDate, $endDate);

// Summarize an affiliate over a period.
$stats = $service->getAggregatedStats($affiliate, $startDate, $endDate);
```

Click-level counts live on the affiliate-currency row only, so period sums never double-count; conversion counts and money are per currency leg. `getAggregatedStats()` converts mixed money to the affiliate currency and nulls totals when an exchange rate is missing — `by_currency` always holds the exact legs:

```php
$stats['revenue_cents']; // int|null
$stats['currency'];      // denomination of the totals
$stats['converted'];     // true when FX math was applied
$stats['by_currency'];   // ['USD' => ['conversions' => ..., ...], ...]
```

## ReportingApi

Generates reports and analytics. Money legs group by conversion currency; totals convert to `affiliates.currency.default` only when legs span currencies, and null when an exchange rate is missing — `by_currency` always holds the exact legs.

```php
use AIArmada\Affiliates\Features\Reporting\Api\ReportingApi;
use Carbon\CarbonImmutable;

$service = app(ReportingApi::class);
$from = CarbonImmutable::now()->subMonth();
$to = CarbonImmutable::now();

$summary = $service->getSummary($from, $to);
// ['attributions', 'conversions', 'revenue_minor', 'commission_minor',
//  'currency', 'converted', 'by_currency']

$top = $service->getTopAffiliates($from, $to, 10);
// One row per affiliate + currency, ranked on converted commission.

$trend = $service->getConversionTrend($from, $to);
// One row per date + currency.

$sources = $service->getTrafficSources($from, $to);
// ['sources' => [...], 'campaigns' => [...]] (counts only)

$subjects = $service->getTopSubjects($from, $to, 10);
$one = $service->affiliateSummary($affiliateId);
// Totals carry 'currency', 'converted', and 'by_currency' like getSummary().
```

## CohortApi

Analyzes affiliate cohorts for trends.

```php
use AIArmada\Affiliates\Features\Reporting\Api\CohortApi;

$analyzer = app(CohortApi::class);

// Monthly cohort breakdown over a window
$monthly = $analyzer->analyzeMonthly($from, $to, monthsToTrack: 12);

// Retention curve
$retention = $analyzer->calculateRetentionCurve($from, $to, maxMonths: 12);

// Lifetime value per affiliate
$ltv = $analyzer->calculateLtv($from, $to);

// Compare cohorts over a window
$comparison = $analyzer->compareCohorts($from, $to);

// Acquisition-source breakdown
$sources = $analyzer->analyzeBySource($from, $to);
```

## PerformanceBonusQueries

Calculates performance bonuses and exposes owner-scoped leaderboards based on approved revenue. Posting is owned separately by `PerformanceBonusPosting`. Calculation captures each recipient's denomination explicitly (configured award amounts remain minor units of that recipient's currency). Posting requires currency and period and never substitutes the recipient's current currency. Ranked awards require a complete batch with unique positions and recipients. Before the first posting, the submitted terms must match the authoritative closed-month calculation under the owner-period advisory lock; legitimately unawarded positions are permitted, but truncated or altered batches are rejected. Every monthly bonus type requires a complete closed-month observation at posting; open-month or partial-month previews cannot later be reused as final terms. All ranked recipients are locked and validated before any credit; a stale candidate aborts the entire batch. Each accepted conversion stores the immutable complete ranking outcome with exact scope, period, currency and credited amounts. The first complete posted ranking freezes all subsequent ranked awards; corrections must be explicit financial adjustments, not another ranking run. An owner-period advisory lock and unique slot keys prevent concurrent or changed rankings from creating duplicate obligations.

```php
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusQueries;

$service = app(PerformanceBonusQueries::class);

// Calculate all configured bonuses for a period
$bonuses = $service->calculateBonuses($from, $to);

// Award the calculated bonuses as approved conversions
$awarded = app(\AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting::class)->award($bonuses);

// Get the owner-scoped approved-revenue leaderboard
$leaderboard = $service->getLeaderboard($from, $to, 10);
```

The query returns native arrays and uses approved conversions and treats `value_minor` as the revenue field. Default bonus calculation uses the previous closed month. An explicit include-global calculation may preview tenant and global candidates together, using the current calculation context; cross-scope previews are non-postable. Actual awards must be calculated and posted separately in each exact owner scope, including explicit global scope. The public leaderboard is a reporting-only view, not an award qualification input; it returns a common currency and conversion indicator, and refuses to rank any partial or unrepresentable currency valuation.

## AttributionDistribution

Implements attribution logic (first-touch, last-touch, linear).

```php
use AIArmada\Affiliates\Features\Attribution\Api\AttributionDistribution;

$model = app(AttributionDistribution::class);

// Select first_touch, last_touch, linear, or the configured default.
$linear = $model->distribute($touches, 'linear');

// Distribute credit across immutable AttributionTouch records
$distribution = $model->distribute($touches);
```

## Merchant Seam Contracts

The network talks to merchants only through merchant-vocabulary seams in
`Contracts/` — the engine never names the external system beyond an opaque
source key:

- `MerchantLedger` — post externally-attributed conversions into merchant
  books. Idempotent on (source, source scope, external reference, event type). The source scope identifies the merchant or other originating business; `source_ref` is tracking context, not financial identity.
  `adjustPosted()` records an idempotent signed revenue and commission delta
  under the root posting, with exact owner-scoped accounting. Approval and
  reversal process the group atomically. `postingsForExternalReference`
  feeds the dual-reporting collision report (the same sale posted by two
  origins means two systems paid it).
- `MerchantIdentity` — resolve merchant affiliates by id or verified general
  email without assuming the network's user model. Email lookup prefers the
  current owner when several active affiliates share an address and ignores
  unverified contact methods.
- `MerchantCatalog` — read-only program snapshots for catalog sync; no
  commission or payout rows are ever written through it.

`aiarmada/affiliate-network` binds its adapters (`AffiliatesLedgerPoster`,
`AffiliatesIdentityReader`, `AffiliatesCatalogReader`) onto these contracts
at boot when the engine is installed.
