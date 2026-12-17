---
title: Models Reference
---

# Models Reference

The affiliates package includes 30 Eloquent models. This reference covers the primary models and their relationships.

## Core Models

### Affiliate

The main affiliate/partner model.

```php
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
```

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `id` | uuid | Primary key |
| `code` | string | Unique affiliate code |
| `handle` | string | Required public handle; normalized lowercase and globally unique |
| `name` | string | Affiliate name |
| `status` | `AIArmada\Affiliates\States\AffiliateStatus` | Spatie model state: `draft`, `pending`, `active`, `paused`, `disabled` |
| `registration_approval_mode` | string | Snapshotted approval mode (auto/open/admin), immutable |
| `commission_type` | CommissionType | Percentage or fixed |
| `commission_rate` | int | Rate in basis points or minor units |
| `currency` | string | ISO currency code |
| `parent_affiliate_id` | uuid | Parent for MLM upline |
| `default_voucher_code` | string | Default voucher for this affiliate |
| `contact_email` | string | Contact email |
| `owner_type` | string | Polymorphic owner type |
| `owner_id` | uuid | Polymorphic owner ID |
| `activated_at` | timestamp | When affiliate was activated |
| `identity_sealed_at` | timestamp | Permanent identity seal; set on claim and retained after revocation |

**Relationships:**

```php
app(\AIArmada\Affiliates\Features\Conversions\Api\ConversionStatisticsReader::class)
    ->count([(string) $affiliate->getKey()], spl_object_id($affiliate->getConnection()));
app(\AIArmada\Affiliates\Features\Attribution\Api\AttributionReportingReader::class)->count($affiliate->id);
app(\AIArmada\Affiliates\Features\Payouts\Api\PayoutAccountingReader::class)->hasAffiliateHistory($affiliate->id, spl_object_id($affiliate->getConnection()));
app(\AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkReader::class)->hasRecords((string) $affiliate->getKey());
$affiliate->parent;           // BelongsTo<Affiliate>
$affiliate->children;         // HasMany<Affiliate>
app(\AIArmada\Affiliates\Features\Programs\Api\ProgramMembershipReader::class)->programIds((string) $affiliate->getKey());
app(\AIArmada\Affiliates\Features\Upline\Api\RankDirectory::class)->label($affiliate->rank_id);
// Optional vouchers are read from the vouchers package by affiliate_id, with owner scope.
```

Commission rules, promotions and volume tiers are program-scoped and owned by Commissions. Use `ProgramCommissionAdministration` and `VolumeTierAdministration` for mutations, and `CommissionCatalogReader`, `CommissionRulePreview` and `VolumeTierReader` for catalog reads.

**Key Methods:**

```php
$affiliate->isActive();                // Check if status is Active
$affiliate->canBeAttributed();         // Active, or pending under open registration
app(\AIArmada\Affiliates\Features\Payouts\Api\PayoutHoldReader::class)->hasActive((string) $affiliate->getKey());     // Check for unreleased payout holds
$affiliate->canRequestPayout();        // True when any balance meets its minimum payout
$affiliate->canRequestPayout('USD');   // True when any USD payer balance meets its minimum
app(\AIArmada\Affiliates\Features\Conversions\Api\BalanceReader::class)->find((string) $affiliate->getKey(), 'USD', $payerReference);
```

### AffiliateAttribution

Tracks when a visitor is attributed to an affiliate.

```php
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
```

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | The credited affiliate |
| `affiliate_code` | string | Code used at time of attribution |
| `subject_type` | string | Neutral subject type (`product`, `order`, etc.) |
| `subject_key` | string | Canonical subject key |
| `subject_instance` | string | Neutral subject instance/context |
| `subject_title_snapshot` | string | Snapshot title for subject at attribution time |
| `cart_identifier` | string | Cart session identifier |
| `cart_instance` | string | Cart instance name |
| `cookie_value` | string | Tracking cookie value |
| `voucher_code` | string | Voucher code if used |
| `landing_url` | string | First page visited |
| `referrer_url` | string | Referring URL |
| `source` | string | UTM source |
| `medium` | string | UTM medium |
| `campaign` | string | UTM campaign |
| `user_agent` | string | Browser user agent |
| `ip_address` | string | Visitor IP |
| `expires_at` | timestamp | Attribution expiry |

**Relationships:**

```php
$attribution->affiliate_id; // Resolve identity through AffiliateReferenceReader.
// Query conversion records by affiliate_attribution_id.  // HasMany<AffiliateConversion>
app(\AIArmada\Affiliates\Features\Attribution\Api\TouchpointReader::class)->distributionTouches($attribution->id);
```

Attribution identity fields describe the originating commerce subject:

- `subject_key` and `cart_identifier` are stored independently with explicit meaning.
- `subject_instance` <-> `cart_instance`

### AffiliateConversion

Records a successful conversion (sale, signup, etc.).

```php
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
```

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | The credited affiliate |
| `affiliate_attribution_id` | uuid | Source attribution |
| `affiliate_payout_id` | uuid | Payout batch (if paid) |
| `subject_type` | string | Neutral subject type |
| `subject_key` | string | Canonical subject key |
| `subject_instance` | string | Neutral subject instance/context |
| `subject_title_snapshot` | string | Snapshot title for subject |
| `external_reference` | string | Neutral external reference |
| `conversion_type` | string | Conversion category (`external`, `adjustment`, `reversal`, `purchase`, etc.) |
| `event_type` | string | Event identity; defaults to `purchase` |
| `parent_conversion_id` | uuid | Original posting for an adjustment or reversal |
| `subtotal_minor` | int | Signed order subtotal or adjustment delta in minor units |
| `value_minor` | int | Signed conversion value or adjustment delta in minor units |
| `commission_minor` | int | Commission amount in minor units |
| `commission_currency` | string | Required. Denominates both `value_minor` and `commission_minor`; no database default — writers must set it explicitly |
| `held_minor` | int | Recorded holding amount, signed for an adjustment companion; group approval releases the net holding amount and clears it |
| `status` | ConversionStatus | pending, qualified, approved, rejected, reversed, paid |
| `occurred_at` | timestamp | When conversion occurred |
| `approved_at` | timestamp | When approved or matured into the payout-eligible state |

**Relationships:**

```php
$conversion->affiliate_id; // Resolve identity through AffiliateReferenceReader.
$conversion->affiliate_attribution_id; // Nullable attribution identity
$conversion->affiliate_payout_id; // nullable payout identity
```

`external_reference`, `value_minor`, `subject_key`, `subject_instance`, and
`commission_currency` are the canonical conversion fields. Cart identity remains on the
attribution record and is not copied into conversion metadata.

Balance side effects are handled by `ApplyConversionAccounting`:

- pending or qualified conversions add commission to `holding_minor`
- approved conversions release commission into `available_minor`
- paid conversions deduct the commission from `available_minor`

A conversion linked to an open (non-terminal) payout is reserved:
`$conversion->assertNotReservedByOpenPayout()` throws until the payout
reaches a terminal state, so reverse/void/reject paths cannot move
money out from under a payout in flight. Cancel or fail the payout
first to release its conversions.

External adjustment rows preserve the original gross commission and record
signed deltas. Pending or qualified groups mature together; approved or paid
roots receive exact signed changes in available balance. Payout selection nets
approved signed adjustment rows against positive conversions, preserving the
amounts and links of completed payouts. Reverse or reject the root rather than
individual adjustment rows. Ordinary holding shortfalls are reported via
`HoldingShortfallDetected` (see [Events](12-events.md)); inconsistent adjusted
holding totals fail closed.

### AffiliatePayout

Batch payout record for commissions.

```php
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
```

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `reference` | string | Unique payout reference |
| `status` | PayoutStatus | Pending, Processing, Completed, Failed, Cancelled |
| `total_minor` | int | Total payout amount |
| `currency` | string | Payout currency |
| `payee_type` | string | Polymorphic payee type |
| `payee_id` | uuid | Polymorphic payee ID |
| `scheduled_at` | timestamp | When payout is scheduled |
| `paid_at` | timestamp | When payment was made |
| `metadata` | array | Additional data (bank details, notes) |

**Relationships:**

```php
app(\AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionIntegrity::class)->summary($payout->id, $payout->owner_type, $payout->owner_id, spl_object_id($payout->getConnection()));
$payout->payee;        // MorphTo (Affiliate or custom)
```

Read payout event history through `PayoutEventHistory::forPayout()`; see [Payouts](08-payouts.md).

## Program Models

### AffiliateProgram

Affiliate program definition with commission rules.

```php
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
```

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `name` | string | Program name |
| `slug` | string | URL-friendly slug |
| `status` | ProgramStatus | draft, active, paused, archived |
| `requires_approval` | bool | Manual approval required |
| `visibility` | ProgramVisibility | public, private |
| `default_commission_rate_basis_points` | int | Default commission |
| `commission_type` | string | Percentage or fixed |
| `cookie_lifetime_days` | int | Attribution window |
| `eligibility_rules` | array | Program requirements |
| `starts_at` | timestamp | Program start date |
| `ends_at` | timestamp | Program end date |

Program tiers and memberships are internal Programs feature records. Use `ProgramTierAdministration`, `MembershipAdministration`, `ProgramMembershipReader` and `ProgramTierManagement` instead of cross-feature ORM relationships.

### AffiliateProgramMembership

Affiliate enrollment in a program.

```php
$membership->affiliate_id; // Resolve identity through AffiliateReferenceReader.
$membership->program;    // BelongsTo<AffiliateProgram>
$membership->tier;       // BelongsTo<AffiliateProgramTier>
```

## Balance & Financial Models

### AffiliateBalance

Real-time balance tracking, partitioned by affiliate, legal payer, and currency. Use `BalanceReader` for balance snapshots and `AffiliateReferenceReader` for affiliate ownership; there is no cross-feature affiliate relation.

```php
use AIArmada\Affiliates\Features\Conversions\Api\BalanceReader;
```

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | The affiliate |
| `available_minor` | int | Available for withdrawal |
| `holding_minor` | int | On hold (maturity, fraud review) |
| `lifetime_earnings_minor` | int | Total earned all-time |
| `minimum_payout_minor` | int | Minimum available balance required before payout |
| `payer_reference` | string | Approved legal payer reference |
| `currency` | string | Balance currency |

**Key Methods:**

```php
$balance = app(BalanceReader::class)->find((string) $affiliate->getKey(), 'USD', $payerReference);
$balance?->availableMinor;
$balance?->holdingMinor;
$balance?->lifetimeEarningsMinor;
$balance?->canRequestPayout() ?? false;
```

### AffiliatePayoutMethod

Stored payout methods.

```php
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutMethod;
```

| Attribute | Type | Description |
|-----------|------|-------------|
| `type` | PayoutMethodType | manual, bank_transfer, paypal, stripe_connect, wise, payoneer, check, wire, crypto |
| `is_default` | bool | Primary method |
| `verified_at` | timestamp | When the method was verified by system |
| `details` | array | Encrypted payout details |

### AffiliatePayoutHold

Temporary holds on payouts.

```php
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutHold;
```

| Attribute | Type | Description |
|-----------|------|-------------|
| `reason` | string | Hold reason |
| `notes` | string | Operator notes |
| `expires_at` | timestamp | Hold expiry |
| `placed_by` | string | Who placed the hold |
| `released_at` | timestamp | When released |

## Fraud & Analytics Models

### AffiliateFraudSignal

Detected fraud signals, owned by the Fraud feature. Use its public API instead of traversing a relationship on the affiliate model.

```php
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
```

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | The affiliate |
| `conversion_id` | uuid | Related conversion |
| `touchpoint_id` | uuid | Related touchpoint |
| `rule_code` | string | Fraud rule that fired (`CLICK_VELOCITY`, `GEO_ANOMALY`, `FINGERPRINT_REPEAT`, `SELF_REFERRAL`, `CONVERSION_VELOCITY`, `FAST_CONVERSION`) |
| `description` | string | Human-readable signal description |
| `severity` | FraudSeverity | low, medium, high, critical |
| `status` | FraudSignalStatus | detected, reviewed, dismissed, confirmed |
| `risk_points` | int | Fraud risk points contributed (FraudSeverity::fromScore() bands at 50/80/100) |
| `evidence` | array | Signal evidence |

### AffiliateDailyStat

Aggregated daily statistics. Affiliate identity is referenced by ID and resolved through Identity APIs.

```php
use AIArmada\Affiliates\Features\Reporting\Models\AffiliateDailyStat;
```

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | The affiliate |
| `date` | date | Statistics date |
| `currency` | string | Row currency; unique with affiliate + date |
| `clicks` | int | Click count (affiliate-currency row only) |
| `unique_clicks` | int | Unique clicks (affiliate-currency row only) |
| `attributions` | int | Attributions (affiliate-currency row only) |
| `conversions` | int | Conversion count in this currency |
| `revenue_cents` | int | Revenue in this currency, minor units |
| `commission_cents` | int | Commission in this currency, minor units |
| `conversion_rate` | float | Day conversion rate (affiliate-currency row only) |
| `epc_cents` | float | This currency's commission per click |

## Upline Models

### AffiliateUpline

Parent-child closure table for MLM structures.

### AffiliateRank

Rank definitions (Bronze, Silver, Gold, etc.).

### AffiliateRankHistory

Rank change history for affiliates.

## Identity Models

### AffiliateCredential

Reusable activity credential for affiliates without an owner yet. Only the
verifier hash is stored; the plaintext secret is returned once at issuance.

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | Owning affiliate |
| `verifier_hash` | string | SHA-256 of the issued secret, unique |
| `status` | string | `active`, `revoked` |
| `issued_at` | timestamp | When the credential was issued |
| `expires_at` | timestamp | Expiry, nullable |
| `last_used_at` | timestamp | Last presentation, nullable |
| `revoked_at` | timestamp | Revocation time, nullable |

### AffiliateOwnershipCapability

One-time ownership proof for claiming an affiliate identity. Reuse is never
reissued while an active capability exists; a lost capability is permanent.

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | Owning affiliate |
| `verifier_hash` | string | SHA-256 of the issued secret, unique |
| `status` | string | `active`, `consumed`, `revoked` |
| `issued_at` | timestamp | When the capability was issued |
| `expires_at` | timestamp | Expiry, nullable |
| `consumed_at` | timestamp | Claim time, nullable |
| `revoked_at` | timestamp | Revocation time, nullable |

### AffiliateClaim

The single immutable association between an affiliate and its claimant.
Revoked rows are preserved as history and continue to seal the affiliate.

**Key Attributes:**

| Attribute | Type | Description |
|-----------|------|-------------|
| `affiliate_id` | uuid | Claimed affiliate, unique |
| `claimant_type` | string | Polymorphic host model type |
| `claimant_id` | string | Polymorphic host model id |
| `status` | string | `active`, `revoked` |
| `claimed_at` | timestamp | When the claim was created |
| `revoked_at` | timestamp | Revocation time, nullable |

## Support Models

### AffiliateSupportTicket / AffiliateSupportMessage

Support ticket system for affiliate queries. Tickets and messages reference an affiliate by ID, not an Eloquent relationship.

### AffiliateTaxDocument

Tax document storage (W-9, 1099). Resolve affiliate identity through the Identity feature's public readers.
