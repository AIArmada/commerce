---
title: Usage
---

# Usage

This package registers resources, pages, and widgets through `FilamentAffiliatesPlugin`.

Registration is config-driven:

- `filament-affiliates.features.admin.*` controls admin surfaces.
- `affiliates.features.commission_tracking.enabled` can force-disable some admin features.

## Admin resources

### Always registered

- `AffiliateResource`

### Feature-gated resources

- `AffiliateConversionResource` (`features.admin.conversions`)
- `AffiliatePayoutResource` (`features.admin.payouts` + commission tracking enabled)
- `AffiliateProgramResource` (`features.admin.programs` + commission tracking enabled)
- `AffiliateCommissionTemplateResource` (`features.admin.commission_management` + commission tracking enabled)
- `AffiliateVolumeTierResource` (`features.admin.commission_management` + commission tracking enabled)
- `AffiliateCreativeResource` (`features.admin.creatives`)
- `AffiliateLinkResource` (`features.admin.links`)
- `AffiliateTouchpointResource` (`features.admin.attribution`)
- `AffiliateRankResource` (`features.admin.ranks`)
- `AffiliateRankHistoryResource` (`features.admin.ranks`)
- `AffiliateSupportTicketResource` (`features.admin.support_compliance`)
- `AffiliateTaxDocumentResource` (`features.admin.support_compliance`)
- `AffiliateUplineResource` (`features.admin.upline_visualization`)
- `AffiliateFraudSignalResource` (`features.admin.fraud_monitoring`)
- `AffiliateCreativeResource` (`features.admin.creatives`)

### Payout creation

The Affiliate Payouts create page requires an affiliate and one or more
approved, unlinked conversions. Search results show each conversion's
reference, commission amount, and currency. The page calls the core
`PayoutAdministration::create()` API, which derives the total, currency, payee, and initial
status from the selected conversions and reserves their available balance.
The client cannot set those accounting fields. A payout can include only one
affiliate and one currency. Failed or cancelled payouts release the
reservation through the core payout status action; completed payouts mark the
selected conversions paid and cannot pay them again.

> **warning**: Breaking change: creating a payout in Filament no longer accepts
> a freely entered total or currency. Before deployment, update operator
> procedures to select the approved conversions being settled. Existing
> manually created payout rows and their linked conversions are left unchanged
> and are not backfilled. Reconcile those records against processor outcomes
> and affiliate balances before deciding whether to create any new payout.

## Admin pages

- `ManageAffiliateCommissionSettings` (always registered)
- `FraudReviewPage` (`features.admin.fraud_monitoring`)
- `PayoutBatchPage` (`features.admin.payouts`)
- `ManageAffiliatePayoutSettings` (`features.admin.payouts`)
- `PerformanceBonusesPage` (`features.admin.payouts`)
- `ManageAffiliateBonusSettings` (`features.admin.commission_management`)
- `ReportsPage` (`features.admin.reports`)

### Performance bonuses

The Performance Bonuses page previews calculated bonuses for a month (counts and minor-unit totals by currency), defaulting to the previous closed month. Open-month previews are provisional; only complete closed-month batches can be awarded as approved conversions. The table below lists awarded bonus conversions as an audit trail. The same flow runs headless via `affiliates:award-bonuses --dry-run` / `affiliates:award-bonuses --month=YYYY-MM [--type=...]`.

### Bonus settings

The Bonus Settings page edits all four performance-bonus programs (top performer, recruitment, consistency, growth) in the `affiliate-bonuses` settings group. Values resolve settings-first with `affiliates.bonuses` config fallback when settings are unmigrated. Performance-bonus rule types are excluded from per-program commission rules because bonuses run globally.

### Payout settings

The Payout Settings page edits the global payout minimum and the per-currency minimum map (minor units) in the `affiliate-payouts` settings group. Values resolve settings-first with `affiliates.payouts` config fallback when settings are unmigrated.

### Reports page currencies

The reports page never blends money across currencies. Summary totals convert to `affiliates.currency.default` only when conversions span currencies; when an exchange rate is missing the total shows `—` with a "Missing exchange rate" hint and the Totals-by-Currency table carries the exact legs. Top-affiliates and trend tables print one row per currency with an explicit Currency column.

## Widgets

### Always registered

- `AffiliateStatsWidget`
- `PerformanceOverviewWidget`
- `RealTimeActivityWidget`

### Feature-gated widgets

- `FraudAlertWidget` (`features.admin.fraud_monitoring`)
- `PayoutQueueWidget` (`features.admin.payouts`)
- `UplineVisualizationWidget` (`features.admin.upline_visualization`)

## Commission tracking gate behavior

When `affiliates.features.commission_tracking.enabled` is `false`, these admin features are suppressed even if enabled in `filament-affiliates` config:

- payouts
- programs
- commission management

## Conversions table

`AffiliateConversionResource` lists conversions with affiliate, reference,
commission, and status columns, plus two provenance columns:

- **Origin** — where the conversion was recorded (`storefront`,
  `marketplace`, `network`, …).
- **Source Ref** — the upstream pointer (network link code, etc.).

Row actions approve, reject, mark paid, and **reverse**. Reverse asks for
a reason and routes through `ConversionAdministration::reverse()`: the original is
marked reversed and a negated companion conversion posts, so readers that
sum posted rows stay correct. All mutations authorize through the
conversion policy (`affiliate-conversion.update`)
and re-resolve the record in owner scope.

## Owner scope and write safety

Resource/page filters are not authorization by themselves.

Write paths should:

- authorize via policy/ability checks,
- re-resolve submitted IDs server-side in owner scope,
- fail validation when IDs are out-of-scope.

Recent hardened write paths include support-ticket, link/program membership, and commission-promotion affiliate targeting flows.

Payout rejection on `PayoutBatchPage` routes through the domain payout-status action and releases reserved funds; affiliate ownership on the affiliate form is resolved server-side from the linked user (submitted owner tuples are never trusted); affiliate pickers search lazily within the current owner scope.

`ManageAffiliateCommissionSettings` requires the `affiliate.manageCommission` ability (`AffiliatePermission::ManageCommission`). Rates are validated as percentages between 0 and 100, and the level count is capped by `affiliates.upline.max_depth`.

## Plugin registration

Register in your panel provider:

```php
use AIArmada\FilamentAffiliates\FilamentAffiliatesPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        ->plugins([
            FilamentAffiliatesPlugin::make(),
        ]);
}
```

## Related docs

- [Configuration](03-configuration.md)
- [Widgets](05-widgets.md)
- [Portal](06-portal.md)

## Creative files

General marketing materials in `AffiliateCreativeResource` and program creatives in the program's relation manager use the official Filament Spatie Media Library upload field. Each creative stores one file in `creative_asset`; uploading a replacement removes the previous file. The upload limit follows `media-library.max_file_size`.

Asset links in admin tables, the creative portal, and joined program details come from the attached media. Image previews use the original image; videos, documents, and creatives without files have no image preview. Text links may use a destination URL without a file.

> **warning**: Breaking change: creative asset URL inputs and external URL fallbacks have been removed. Upload the creative file through the Media Library field. No existing asset URLs are imported or backfilled.


Affiliate forms and tables expose the public handle. Link creation offers Short
and Branded styles and a campaign name; the issued tracking URL is read-only on
edit. Core validation enforces handle policy and uniqueness beyond the UI.

### Verify payout settlement

The payout row action **Verify Settlement** invokes the native Affiliates settlement verifier. Supply an optional payment lookup reference for externally reported outcomes; a previously recorded provider reference is reused when present. The action does not mark a payout paid based on a reference or operator confirmation alone. An unresolved provider lease or missing independent evidence prevents completion. The payout detail page displays the legal payer, provider reference and independently recorded evidence when available.

## Conversion evidence review

The Conversion Evidence Review page is registered under the attribution feature.
Access requires the host's `affiliate.reviewEvidence` permission (`AffiliatePermission::ReviewEvidence`) and bindings
for ConversionEvidenceClaimAccess and ConversionEvidenceClaimDeadlines. An
operator supplies a merchant scope, pages through its claims, selects one to
inspect immutable history, and submits a merchant response or independent
review using the selected version. Domain operation authorization and exact
owner scoping apply again to every read and transition. Appeal deadlines are
resolved by the server policy, not by the form. The page never records a
conversion or authorizes payment. Customer submission and appeal use the
host's explicitly registered customer transport.
